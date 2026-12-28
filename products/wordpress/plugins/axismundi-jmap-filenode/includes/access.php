<?php
/**
 * Access control for draft-ietf-jmap-filenode-22 section 6.
 *
 * Users with direct Account access (owner, or a JMAP delegate) see every node: write access holds every right,
 * read access holds mayRead only. Anyone else sees what Directory access lists grant their Principals: the union
 * of the entries on a node and its ancestors (inherited rights are a floor), plus the path down to any Directory
 * shared with them. Only personal Account Principals receive shares; group membership is not defined yet and is
 * never inferred from ActivityPub.
 */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

use function Axismundi\Jmap\{account_access, account_actor, account_actors, account_is_personal};

/** The Principals that stand for this user in access lists: those of their personal Accounts. */
function user_principals( int $user ) : array {
	$ids = array();
	if ( $user > 0 && \Axismundi\Jmap\Principals\ready() ) {
		foreach ( account_actors( $user ) as $account => $actor ) {
			if ( ! account_is_personal( $actor, $user ) || ! \Axismundi\Jmap\Principals\live_account( (string) $account ) ) { continue; }
			$id = \Axismundi\Jmap\Principals\for_account( (string) $account );
			if ( null !== $id ) { $ids[] = $id; }
		}
	}
	return $ids;
}

/** The Account a Principal stands for, when it may receive a share: a live personal Account. */
function shareable_principal( string $principal ) : ?string {
	$row = \Axismundi\Jmap\Principals\ready() ? \Axismundi\Jmap\Principals\row( $principal ) : null;
	$account = $row ? \Axismundi\Jmap\account_id_for_actor( (int) $row['actor_id'] ) : null;
	$actor = $account ? account_actor( $account ) : null;
	if ( ! $actor || ! \Axismundi\Jmap\Principals\live_account( $account ) ) { return null; }
	$author = (int) $actor->get_actor_author();
	return $author > 0 && account_is_personal( $actor, $author ) ? $account : null;
}

/** Accounts where an access list grants this user anything, and the user has no direct access. */
function shared_accounts( int $user, bool $subscribed_only = false ) : array {
	global $wpdb;
	$mine = user_principals( $user );
	if ( ! $mine || ! preview_ready() ) { return array(); }
	$holders = implode( ',', array_fill( 0, count( $mine ), '%s' ) );
	$accounts = checked( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT account_id FROM %i WHERE principal_id IN ({$holders}) ORDER BY account_id", table( 'shares' ), ...$mine ) ) );
	$result = array();
	foreach ( $accounts as $account ) {
		$actor = account_actor( (string) $account );
		if ( $actor && null === account_access( $actor, $user ) && View::of( (string) $account, $user )->granted ) { $result[] = (string) $account; }
	}
	return $result;
}

/** Owners of Accounts that share folders with the user, and Principals the user's Accounts share folders with. */
function related_principals( int $user ) : array {
	if ( ! preview_ready() ) { return array(); }
	$ids = array();
	foreach ( shared_accounts( $user ) as $account ) {
		$id = \Axismundi\Jmap\Principals\for_account( (string) $account );
		if ( null !== $id ) { $ids[] = $id; }
	}
	global $wpdb;
	// Outgoing: only the user's own personal Account. A delegate of someone else's Account does not get
	// related to whoever that owner shares with (the ids are still on the nodes' shareWith, and get by id works).
	foreach ( \Axismundi\Jmap\account_actors( $user ) as $account => $actor ) {
		if ( ! \Axismundi\Jmap\account_is_personal( $actor, $user ) ) { continue; }
		$ids = array_merge( $ids, (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT principal_id FROM %i WHERE account_id=%s', table( 'shares' ), (string) $account ) ) );
	}
	return array_map( 'strval', $ids );
}

/** Whether the Account's role ceiling allows a permission; always true before the role store is installed. */
function ceiling_allows( \Axismundi_Actor $actor, string $permission ) : bool {
	return ! \Axismundi\Jmap\entitlement_ready()
		|| \Axismundi\Jmap\entitlement_account_allows( $actor->get_identity_id(), $permission, \Axismundi\Jmap\runtime_registry() );
}


final class View {
	/** 'write' or 'read' (direct Account access), 'shared' (through access lists), or 'none'. */
	public string $mode;
	/** The Account id, when built by of(): the role ceiling narrows the reported myRights. */
	public string $account = '';
	public array $tree;
	public array $shares;
	/** Directory ids whose own access list grants this user anything. */
	public array $granted = array();
	private array $mine;
	private array $rights = array();
	private array $path = array();
	private ?array $mask = null;

	public static function of( string $account, int $user, ?array $tree = null, ?array $shares = null ) : self {
		$view = new self();
		$view->account = $account;
		$actor = account_actor( $account );
		$direct = $actor ? account_access( $actor, $user ) : null;
		$view->tree = $tree ?? nodes( $account );
		$view->shares = $shares ?? shares_of( $account );
		if ( null !== $direct ) {
			$view->mine = array();
			$view->mode = $direct;
			return $view;
		}
		return self::through( $view->tree, $view->shares, user_principals( $user ), $view );
	}

	/** What the access lists alone give these Principals over a given tree. */
	public static function through( array $tree, array $shares, array $principals, ?self $view = null ) : self {
		$view ??= new self();
		$view->tree = $tree;
		$view->shares = $shares;
		$view->mine = $principals;
		$view->mode = 'none';
		foreach ( $view->shares as $directory => $entries ) {
			if ( ! isset( $view->tree[$directory] ) ) { continue; }
			foreach ( $view->mine as $principal ) {
				if ( in_array( true, $entries[$principal] ?? array(), true ) ) { $view->granted[ (string) $directory ] = true; }
			}
		}
		if ( $view->granted ) { $view->mode = 'shared'; }
		foreach ( array_keys( $view->granted ) as $directory ) {
			foreach ( lineage( (string) $directory, $view->tree ) as $id ) { $view->path[$id] = true; }
		}
		return $view;
	}

	/** The view of a user with write access to the Account, for write results. */
	public static function owner( array $tree, array $shares ) : self {
		$view = new self();
		$view->mode = 'write';
		$view->tree = $tree;
		$view->shares = $shares;
		$view->mine = array();
		return $view;
	}

	/** Every right of the Account's write access: what a node holds for its owner. */
	public static function all( bool $value ) : array {
		return array_fill_keys( RIGHTS, $value );
	}

	/** The user's rights on a node; a node without myRights of its own takes its parent's (section 6). */
	public function rights( string $id ) : array {
		if ( 'write' === $this->mode ) { return self::all( true ); }
		if ( 'read' === $this->mode ) { return array( 'mayRead' => true ) + self::all( false ); }
		if ( ! isset( $this->tree[$id] ) || 'none' === $this->mode ) { return self::all( false ); }
		if ( 'Directory' !== $this->tree[$id]['node_type'] ) {
			$parent = (string) $this->tree[$id]['parent_id'];
			return '' === $parent ? self::all( false ) : $this->rights( $parent );
		}
		if ( isset( $this->rights[$id] ) ) { return $this->rights[$id]; }
		$parent = (string) $this->tree[$id]['parent_id'];
		$result = '' === $parent ? self::all( false ) : $this->rights( $parent );
		foreach ( $this->mine as $principal ) {
			foreach ( $this->shares[$id][$principal] ?? array() as $name => $value ) { $result[$name] = $result[$name] || $value; }
		}
		return $this->rights[$id] = $result;
	}

	/**
	 * myRights as the wire reports them: access-list rights narrowed by the Account's role ceiling, which
	 * dispatch enforces per verb. rights() itself (and the change records built from it) stays unnarrowed.
	 * Only rights that a write verb exercises are narrowed. mayRead is not: jmapFileNodeGet forbids calling
	 * FileNode/get, it does not change what a node lets its reader read, so get, query filters and myRights
	 * all keep reading mayRead from the access list alone.
	 */
	public function reported_rights( string $id ) : array {
		$rights = $this->rights( $id );
		if ( '' === $this->account || ! \Axismundi\Jmap\entitlement_ready() ) { return $rights; }
		if ( null === $this->mask ) {
			$actor = account_actor( $this->account );
			$this->mask = array();
			foreach ( array( 'mayAddChildren' => 'jmapFileNodeCreate', 'mayRename' => 'jmapFileNodeUpdate',
				'mayDelete' => 'jmapFileNodeDestroy', 'mayModifyContent' => 'jmapFileNodeUpdate', 'mayShare' => 'fileNodeShare' ) as $right => $permission ) {
				$this->mask[ $right ] = $actor && ceiling_allows( $actor, $permission );
			}
		}
		foreach ( $this->mask as $right => $allowed ) { $rights[ $right ] = $rights[ $right ] && $allowed; }
		return $rights;
	}

	public function may_read( string $id ) : bool {
		return isset( $this->tree[$id] ) && $this->rights( $id )['mayRead'];
	}

	/** Section 6: readable through itself or an ancestor, or on the path to a Directory shared with the user. */
	public function discoverable( string $id ) : bool {
		return isset( $this->tree[$id] ) && ( $this->may_read( $id ) || isset( $this->path[$id] ) );
	}

	/** The access list a user with mayShare sees; null without it or when the Directory is shared with no one. */
	public function share_with( string $id ) : ?object {
		// The reported (ceiling-narrowed) right, so shareWith and myRights.mayShare never disagree.
		if ( ! $this->reported_rights( $id )['mayShare'] || empty( $this->shares[$id] ) ) { return null; }
		$list = array();
		foreach ( $this->shares[$id] as $principal => $rights ) { $list[ (string) $principal ] = (object) $rights; }
		return (object) $list;
	}

	public function sees_everything() : bool {
		return 'write' === $this->mode || 'read' === $this->mode;
	}

	public function principals() : array {
		return $this->mine;
	}
}

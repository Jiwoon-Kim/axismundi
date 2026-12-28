<?php
/** In-process Session projection; no discovery or transport registration. @package AxismundiJmap */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

/** Whether a registered capability's storage is ready; a module whose migration has not run says no. */
function capability_ready( string $uri ) : bool {
	return (bool) apply_filters( 'axismundi_jmap_capability_ready', true, $uri );
}

/** Providers must check Actor feature assignment, backend availability and User rights. */
final class AccountCapability {
	public function __construct( public readonly \stdClass $properties, public readonly bool $writable ) {}
}

final class SessionProjector {
	private ?\Closure $policy_resolver;
	public function __construct( private readonly Registry $registry, ?callable $policy_resolver = null ) {
		$this->policy_resolver = null === $policy_resolver ? null : \Closure::fromCallable( $policy_resolver );
		if ( ! $registry->supports( CORE ) || null === $registry->method( 'Core/echo' ) ) {
			throw new \LogicException( 'Session projection requires the Core registry.' );
		}
		$registry->freeze();
	}

	/**
	 * Whether the Account role ceiling applies. An injected policy resolver replaces the whole policy
	 * layer, of which the ceiling is the successor; only audits inject one, to isolate providers.
	 */
	private function ceiling() : bool {
		return null === $this->policy_resolver && entitlement_ready();
	}

	/** Callers cannot use a request parameter to inspect another User's Session. */
	private function user( int $user_id ) : \WP_User {
		$user = get_userdata( $user_id );
		if ( $user_id <= 0 || $user_id !== get_current_user_id() || ! $user ) {
			throw new \InvalidArgumentException( 'The authenticated current User is required.' );
		}
		if ( ! access_ready() ) {
			throw new \LogicException( 'Actors Account migration is incomplete.' );
		}
		return $user;
	}

	/** No acting-Actor dependency, implicit grants, or first-Account default. */
	public function accounts( int $user_id ) : \stdClass {
		$this->user( $user_id );
		$accounts = new \stdClass();
		$primary = new \stdClass();
		$providers = $this->registry->account_providers();
		foreach ( account_actors( $user_id ) as $id => $actor ) {
			$accounts->{$id} = $this->project_account( $actor, $user_id );
		}
		$shared_types = array();
		foreach ( $this->shared_actors( $user_id, $shared_types ) as $id => $actor ) {
			if ( isset( $accounts->{$id} ) ) { continue; }
			$account = $this->project_account( $actor, $user_id, only: $shared_types[ $id ] );
			if ( get_object_vars( $account->accountCapabilities ) ) { $accounts->{$id} = $account; }
		}
		foreach ( $providers as $uri => $entry ) {
			$id = primary_account( $user_id, $uri, $accounts );
			if ( null !== $id ) { $primary->{$uri} = $id; }
		}
		return (object) array( 'accounts' => $accounts, 'primaryAccounts' => $primary );
	}

	/** Engine authorization must re-resolve current access, never reuse a Session snapshot. */
	public function account( string $account_id, int $user_id ) : ?\stdClass {
		$this->user( $user_id );
		$actor = resolve_account_actor( $account_id, $user_id ) ?? ( $this->shared_actors( $user_id )[ $account_id ] ?? null );
		return null === $actor ? null : $this->project_account( $actor, $user_id );
	}

	/** Reused by protocol methods and in-process WordPress consumers. */
	public function authorize( string $account_id, int $user_id, string $capability, bool $writes, array $permissions = array() ) : \stdClass {
		$this->user( $user_id );
		// A registered capability whose storage is not ready (a migration has not finished) is temporarily
		// unavailable for every Account: answering accountNotFound or accountNotSupportedByMethod would read
		// as lasting, and a user reaching the Account only through a share cannot be resolved until then.
		if ( ! capability_ready( $capability ) ) { throw new MethodError( 'serverUnavailable' ); }
		$actor = resolve_account_actor( $account_id, $user_id ) ?? ( $this->shared_actors( $user_id )[ $account_id ] ?? null );
		if ( null === $actor ) { throw new MethodError( 'accountNotFound' ); }
		$grants = array();
		$account = $this->project_account( $actor, $user_id, $grants );
		if ( ! isset( $grants[ $capability ] ) ) { throw new MethodError( 'accountNotSupportedByMethod' ); }
		if ( $writes && ! $grants[ $capability ]->writable ) { throw new MethodError( 'accountReadOnly' ); }
		// The Account role ceiling, per permission this call uses. Delegation and object ACLs were applied
		// above (the share path through the provider grant), so a share-only caller passes that layer here.
		foreach ( $permissions as $permission ) {
			if ( $this->ceiling() && ! user_account_allows( $user_id, $actor, $permission, $this->registry, static fn() => true ) ) {
				throw new MethodError( 'forbidden', 'The Account does not allow this operation.' );
			}
		}
		return $account;
	}

	/** Resource sharing identifies candidates; each capability still grants independently. */
	private function shared_actors( int $user_id, ?array &$shared_types = null ) : array {
		$result = array();
		foreach ( $this->registry->account_providers() as $uri => $entry ) {
			if ( null === $entry['shared_accounts'] ) { continue; }
			foreach ( ( $entry['shared_accounts'] )( $user_id, false ) as $id ) {
				$actor = account_actor( $id );
				if ( $actor && ! in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true ) ) {
					$result[ $id ] = $actor;
					if ( null !== $shared_types ) { $shared_types[ $id ][ $uri ] = true; }
				}
			}
		}
		return $result;
	}

	private function project_account( \Axismundi_Actor $actor, int $user_id, ?array &$grants = null, ?array $only = null ) : \stdClass {
		$caps = new \stdClass();
		$writable = false;
		$grants = array();
		$id = $actor->get_identity_id();
		$allowed = $this->ceiling() ? account_allowed_permissions( $id, $this->registry ) : null;
		foreach ( $this->registry->account_providers() as $uri => $entry ) {
			if ( null !== $only && ! isset( $only[ $uri ] ) ) { continue; }
			if ( ! capability_ready( $uri ) ) { continue; }
			if ( null !== $allowed ) {
				// The role ceiling decides whether the Account has the capability at all. Limits still come
				// from the legacy policy row until quota moves to the Account (DESIGN-ACCOUNT-ENTITLEMENTS.md §6).
				if ( ! account_capability_allowed( $id, $uri, $this->registry, false, $allowed ) ) { continue; }
				$policy = requires_policy( $uri, $this->registry, $id ) ? account_policy( $id, $uri ) : null;
				$policy = (object) array( 'enabled' => true, 'limits' => $policy->limits ?? new \stdClass() );
			} else {
				$policy = ! requires_policy( $uri, $this->registry, $id ) ? (object) array( 'enabled' => true, 'limits' => new \stdClass() )
					: ( null === $this->policy_resolver ? account_policy( $id, $uri ) : ( $this->policy_resolver )( $id, $uri ) );
				if ( null === $policy || ! ( $policy->enabled ?? false ) ) { continue; }
			}
			if ( ! ( $policy->limits ?? null ) instanceof \stdClass || ! $this->registry->validate_policy( $uri, $policy->limits ) ) { throw new \LogicException( 'Invalid Account capability policy.' ); }
			$grant = ( $entry['provider'] )( $actor, $user_id, copy_json( $policy->limits ) );
			if ( null === $grant ) {
				continue;
			}
			if ( ! $grant instanceof AccountCapability ) {
				throw new \LogicException( 'Account providers must return AccountCapability or null.' );
			}
			if ( null !== $allowed && $grant->writable && ! account_capability_allowed( $id, $uri, $this->registry, true, $allowed ) ) {
				$grant = new AccountCapability( $grant->properties, false );
			}
			$caps->{$uri} = copy_json( $grant->properties );
			$grants[ $uri ] = $grant;
			$writable = $writable || $grant->writable;
		}
		$account = (object) array(
			'name' => account_label( $actor ),
			'isPersonal' => null === $only && account_is_personal( $actor, $user_id ),
			'isReadOnly' => ! $writable,
			'accountCapabilities' => $caps,
		);
		$account = apply_filters( 'axismundi_jmap_account_projection', $account, $actor, $user_id );
		if ( null !== $only ) {
			// An Account reached only through a share shows the shared capabilities, plus descriptive entries a
			// module asks to keep (principals:owner names whose data it is; it grants no methods).
			$keep = (array) apply_filters( 'axismundi_jmap_shared_account_keeps', $only, $actor, $user_id );
			$account->accountCapabilities = (object) array_intersect_key( get_object_vars( $account->accountCapabilities ), $keep );
		}
		return $account;
	}

	/** Only an explicit transport contract can supply the required Session URLs and limits. */
	public function build( int $user_id, \stdClass $transport, \stdClass $core ) : \stdClass {
		$user = $this->user( $user_id );
		$this->validate_transport( $transport, $core );
		$projection = $this->accounts( $user_id );
		$capabilities = (object) array( CORE => copy_json( $core ) );
		foreach ( $this->registry->account_providers() as $uri => $entry ) {
			if ( capability_ready( $uri ) ) { $capabilities->{$uri} = $entry['server']; }
		}
		$session = (object) array(
			'capabilities' => $capabilities,
			'accounts' => $projection->accounts,
			'primaryAccounts' => $projection->primaryAccounts,
			'username' => $user->user_login,
			'apiUrl' => $transport->apiUrl,
			'downloadUrl' => $transport->downloadUrl,
			'uploadUrl' => $transport->uploadUrl,
			'eventSourceUrl' => $transport->eventSourceUrl,
		);
		$session->state = hash( 'sha256', $user_id . ':' . json_encode( $this->canonical( $session ), JSON_THROW_ON_ERROR ) );
		return $session;
	}

	private function validate_transport( \stdClass $transport, \stdClass $core ) : void {
		$variables = array( 'apiUrl' => array(), 'downloadUrl' => array( 'accountId', 'blobId', 'type', 'name' ), 'uploadUrl' => array( 'accountId' ), 'eventSourceUrl' => array( 'types', 'closeafter', 'ping' ) );
		foreach ( $variables as $key => $required ) {
			$url = $transport->{$key} ?? null;
			if ( ! is_string( $url ) || preg_match( '/[\x00-\x20\x7f]/', $url ) ) {
				throw new \InvalidArgumentException( 'Missing or invalid Session URL.' );
			}
			$literal = preg_replace( '/\{[A-Za-z][A-Za-z0-9]*\}/', 'value', $url );
			$parts = wp_parse_url( $literal );
			// NON-STANDARD: wp-env loopback HTTP is allowed only in explicitly local/development installs.
			$local_http = is_array( $parts ) && 'http' === ( $parts['scheme'] ?? '' )
				&& in_array( strtolower( $parts['host'] ?? '' ), array( 'localhost', '127.0.0.1', '[::1]' ), true )
				&& function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
			if ( str_contains( $literal, '{' ) || str_contains( $literal, '}' ) || ! is_array( $parts )
				|| ( 'https' !== ( $parts['scheme'] ?? '' ) && ! $local_http ) || empty( $parts['host'] )
				|| isset( $parts['user'] ) || isset( $parts['fragment'] ) || ! filter_var( $literal, FILTER_VALIDATE_URL ) ) {
				throw new \InvalidArgumentException( 'Session URLs require HTTPS and level-1 templates without credentials or fragments.' );
			}
			preg_match_all( '/\{([A-Za-z][A-Za-z0-9]*)\}/', $url, $matches );
			$found = array_unique( $matches[1] );
			if ( array_diff( $required, $found ) || array_diff( $found, $required ) ) {
				throw new \InvalidArgumentException( 'Invalid Session URL template variables.' );
			}
		}
		foreach ( array( 'maxSizeUpload', 'maxConcurrentUpload', 'maxSizeRequest', 'maxConcurrentRequests', 'maxCallsInRequest', 'maxObjectsInGet', 'maxObjectsInSet' ) as $key ) {
			$value = $core->{$key} ?? null;
			if ( ! is_int( $value ) || $value < 0 || $value > 9007199254740991 ) {
				throw new \InvalidArgumentException( 'Missing or invalid Core unsigned limit.' );
			}
		}
		if ( ! is_array( $core->collationAlgorithms ?? null ) || ! array_is_list( $core->collationAlgorithms ) ) {
			throw new \InvalidArgumentException( 'Core collationAlgorithms must be a string list.' );
		}
		foreach ( $core->collationAlgorithms as $algorithm ) {
			if ( ! is_string( $algorithm ) ) {
				throw new \InvalidArgumentException( 'Invalid collation algorithm.' );
			}
		}
	}

	/** Object key order is not a Session change; array order remains significant. */
	private function canonical( mixed $value ) : mixed {
		if ( $value instanceof \stdClass ) {
			$members = get_object_vars( $value );
			ksort( $members, SORT_STRING );
			$value = (object) array_map( fn( $member ) => $this->canonical( $member ), $members );
		} elseif ( is_array( $value ) ) {
			$value = array_map( fn( $member ) => $this->canonical( $member ), $value );
		}
		return $value;
	}
}

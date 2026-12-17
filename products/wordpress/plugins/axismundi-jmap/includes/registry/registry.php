<?php
/** Explicit in-process method registration. @package AxismundiJmap */

namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

final class Registry {

	private array $capabilities = array();
	private array $capability_conflicts = array();
	private array $methods = array();
	private array $method_variants = array();
	private array $types = array();
	private array $account_providers = array();
	private bool $frozen = false;

	public function register_capability( string $uri ) : void {
		if ( $this->frozen || strlen( $uri ) > 255 || ! preg_match( '/\A[A-Za-z][A-Za-z0-9+.-]*:[\x21-\x7e]+\z/D', $uri ) || isset( $this->capabilities[ $uri ] ) ) {
			throw new \LogicException( 'Invalid, duplicate, or frozen capability registration.' );
		}
		$this->capabilities[ $uri ] = true;
	}

	/** Account-bound handlers require a live authorization resolver on every call. */
	public function register_method( string $name, string $capability, callable $handler, bool $account_bound = false, bool $writes = false ) : void {
		if ( $this->frozen || ! isset( $this->capabilities[ $capability ] ) || isset( $this->methods[ $name ] )
			|| 1 !== preg_match( '/\A[A-Za-z][A-Za-z0-9]*\/[A-Za-z][A-Za-z0-9]*\z/D', $name )
			|| ( $writes && ! $account_bound ) ) {
			throw new \LogicException( 'Invalid, duplicate, or frozen method registration.' );
		}
		$this->methods[ $name ] = array(
			'capability' => $capability,
			'handler' => $handler,
			'account_bound' => $account_bound,
			'writes' => $writes,
		);
	}

	public function freeze() : void {
		$this->frozen = true;
	}

	/** Inventory existing operations for the legacy store migration, not request authorization. */
	public function legacy_permission_catalog() : array {
		$catalog = array( CORE => array( 'jmapBlobUpload', 'jmapBlobDownload' ) );
		foreach ( $this->methods as $name => $method ) {
			if ( ! $method['account_bound'] ) { continue; }
			[ $type, $operation ] = explode( '/', $name );
			$operations = 'set' === $operation ? array( 'Create', 'Update', 'Destroy' ) : array( ucfirst( $operation ) );
			// Blob/set destroy releases the caller's binding, not shared content.
			if ( 'Blob/set' === $name ) { $operations = array( 'Create', 'Update', 'ReleaseUpload' ); }
			if ( 'TodoList/set' === $name ) { $operations[] = 'Share'; }
			if ( 'FileNode/set' === $name ) { $catalog[ $method['capability'] ][] = 'fileNodeShare'; }
			foreach ( array( $method['capability'], ...array_keys( $this->method_variants[ $name ] ?? array() ) ) as $uri ) {
				foreach ( $operations as $verb ) { $catalog[ $uri ][] = 'jmap' . $type . $verb; }
			}
		}
		return array_map( static fn( $items ) => array_values( array_unique( $items ) ), $catalog );
	}

	/**
	 * Every registered Account permission with the capabilities that carry it and whether it writes.
	 * Modules register methods at runtime, so this is the permission registry: a permission exists
	 * because a method exists. Used for role seeding and the legacy/new parity audit.
	 */
	public function permission_catalog() : array {
		// "writes" is what dispatch requires of the Account (the method's registered flag), not a guess from
		// the verb: Principal/set is registered without it, and its handler decides what may change.
		$writes = array( 'jmapBlobUpload' => true, 'jmapBlobDownload' => false, 'fileNodeShare' => true );
		foreach ( $this->methods as $name => $method ) {
			if ( ! $method['account_bound'] ) { continue; }
			[ $type, $operation ] = explode( '/', $name );
			$operations = 'set' === $operation ? array( 'Create', 'Update', 'Destroy' ) : array( ucfirst( $operation ) );
			if ( 'Blob/set' === $name ) { $operations = array( 'Create', 'Update', 'ReleaseUpload' ); }
			if ( 'TodoList/set' === $name ) { $operations[] = 'Share'; }
			foreach ( $operations as $verb ) { $writes[ 'jmap' . $type . $verb ] = $method['writes']; }
		}
		$result = array();
		foreach ( $this->legacy_permission_catalog() as $uri => $permissions ) {
			foreach ( $permissions as $permission ) {
				$result[ $permission ]['capabilities'][] = $uri;
				$result[ $permission ]['writes'] = $writes[ $permission ];
			}
		}
		return $result;
	}

	/** Capabilities an Account receives only when a policy enables them (opt-in modules). */
	public function policy_capabilities() : array {
		return array_keys( array_filter( $this->account_providers, static fn( $entry ) => $entry['requires_policy'] ) );
	}

	public function register_capability_conflict( string $left, string $right ) : void {
		if ( $this->frozen || $left === $right || ! $this->supports( $left ) || ! $this->supports( $right )
			|| isset( $this->capability_conflicts[$left][$right], $this->capability_conflicts[$right][$left] ) ) {
			throw new \LogicException( 'Invalid, duplicate, or frozen capability conflict.' );
		}
		$this->capability_conflicts[$left][$right] = $this->capability_conflicts[$right][$left] = true;
	}

	public function capability_conflict( array $using ) : ?array {
		$active = array_fill_keys( $using, true );
		foreach ( $active as $uri => $_ ) {
			$conflicts = array_intersect_key( $this->capability_conflicts[$uri] ?? array(), $active );
			if ( $conflicts ) { return array( $uri, array_key_first( $conflicts ) ); }
		}
		return null;
	}

	/** Let a mutually exclusive capability use the same implementation and access mode. */
	public function register_method_variant( string $name, string $capability ) : void {
		if ( $this->frozen || ! isset( $this->methods[ $name ] ) || ! $this->supports( $capability )
			|| $capability === $this->methods[ $name ]['capability'] || isset( $this->method_variants[ $name ][ $capability ] ) ) {
			throw new \LogicException( 'Invalid method variant.' );
		}
		$this->method_variants[ $name ][ $capability ] = true;
	}

	/** Type ownership is independent of implemented methods and Account capability grants. */
	public function register_type( string $name, string $capability, string $reference ) : void {
		if ( $this->frozen || ! $this->supports( $capability ) || isset( $this->types[ $name ] )
			|| 1 !== preg_match( '/\A[A-Za-z][A-Za-z0-9]*\z/D', $name )
			|| ! filter_var( $reference, FILTER_VALIDATE_URL ) || ! str_starts_with( $reference, 'https://' ) ) {
			throw new \LogicException( 'Invalid, duplicate, or frozen data type registration.' );
		}
		$this->types[ $name ] = array( 'capability' => $capability, 'reference' => $reference );
	}

	public function type( string $name ) : ?array { return $this->types[ $name ] ?? null; }

	/** Explicit server declaration plus a live, User-relative Account grant provider. */
	public function register_account_provider( string $capability, \stdClass $server, callable $provider, string $purpose, ?callable $validate_policy = null, ?callable $shared_accounts = null, bool $requires_policy = true ) : void {
		if ( $this->frozen || ! $this->supports( $capability ) || CORE === $capability
			|| isset( $this->account_providers[ $capability ] )
			|| 1 !== preg_match( '/\A[a-z][a-z0-9_-]{0,63}\z/D', $purpose ) ) {
			throw new \LogicException( 'Invalid, duplicate, or frozen Account provider.' );
		}
		$has_method = false;
		foreach ( $this->methods as $method ) {
			$has_method = $has_method || ( $method['capability'] === $capability && $method['account_bound'] );
		}
		if ( ! $has_method ) {
			throw new \LogicException( 'An Account provider requires a registered Account-bound method.' );
		}
		$this->account_providers[ $capability ] = array(
			'server' => copy_json( $server ), 'provider' => \Closure::fromCallable( $provider ), 'purpose' => $purpose,
			'validate_policy' => null === $validate_policy ? static fn( \stdClass $limits ) : bool => array() === get_object_vars( $limits ) : \Closure::fromCallable( $validate_policy ),
			'shared_accounts' => null === $shared_accounts ? null : \Closure::fromCallable( $shared_accounts ),
			'requires_policy' => $requires_policy,
		);
	}

	public function validate_policy( string $capability, \stdClass $limits ) : bool {
		$entry = $this->account_providers[ $capability ] ?? null;
		return null !== $entry && true === ( $entry['validate_policy'] )( copy_json( $limits ) );
	}

	public function account_providers() : array {
		$result = $this->account_providers;
		foreach ( $result as &$entry ) {
			$entry['server'] = copy_json( $entry['server'] );
		}
		return $result;
	}

	public function supports( string $uri ) : bool {
		return isset( $this->capabilities[ $uri ] );
	}

	public function method( string $name, ?array $using = null ) : ?array {
		$method = $this->methods[ $name ] ?? null;
		if ( null === $using || ! $method || in_array( $method['capability'], $using, true ) ) { return $method; }
		foreach ( $using as $capability ) {
			if ( isset( $this->method_variants[ $name ][ $capability ] ) ) {
				$method['capability'] = $capability;
				return $method;
			}
		}
		return null;
	}
}

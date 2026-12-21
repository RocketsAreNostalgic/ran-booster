<?php
/**
 * Request-local internal service container for RAN Booster Core wiring.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Internal;

use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Core's request-local composition mechanism.
 *
 * @internal This is not an extension API or a confidentiality boundary.
 */
final class CoreContainer {

	/** @var array<string, array{entry: callable|object, shared: bool}> */
	private array $bindings = array();

	/** @var array<string, mixed> */
	private array $memoized = array();

	/**
	 * Register a service instance or factory; when $shared is true, a factory result is cached for this container's lifetime.
	 *
	 * @internal Core composition only; this is not an extension API.
	 *
	 * @param callable|object $binding Factory callable receiving this container, or a concrete service instance.
	 */
	public function bind( string $id, callable|object $binding, bool $shared = false ): void {
		$this->bindings[ $id ] = array(
			'entry'  => $binding,
			'shared' => $shared,
		);
		unset( $this->memoized[ $id ] );
	}

	/**
	 * Resolve a bound service or autowire a concrete class through its constructor.
	 *
	 * @internal Core composition only; this is not an extension API.
	 *
	 * @return mixed Bound factories may return any value; autowired services are objects.
	 * @throws ReflectionException When an unbound class name does not exist.
	 */
	public function make( string $id ): mixed {
		if ( array_key_exists( $id, $this->memoized ) ) {
			return $this->memoized[ $id ];
		}

		if ( isset( $this->bindings[ $id ] ) ) {
			return $this->resolve_binding( $id, $this->bindings[ $id ]['entry'], $this->bindings[ $id ]['shared'] );
		}

		return $this->autowire( $id );
	}

	/** @param callable|object $entry Registered factory or object instance. */
	private function resolve_binding( string $id, callable|object $entry, bool $shared ): mixed {
		if ( ! is_callable( $entry ) ) {
			return $entry;
		}

		$result = $entry( $this );
		if ( $shared ) {
			$this->memoized[ $id ] = $result;
		}

		return $result;
	}

	/** @throws ReflectionException When the requested class name does not exist. */
	private function autowire( string $class_name ): object {
		if ( ! class_exists( $class_name ) && ! interface_exists( $class_name, false ) && ! trait_exists( $class_name, false ) ) {
			throw new ReflectionException( 'The requested Core service class does not exist.' );
		}

		$reflection  = new ReflectionClass( $class_name );
		$constructor = $reflection->getConstructor();
		$parameters  = null === $constructor ? array() : $constructor->getParameters();

		if ( array() === $parameters ) {
			return new $class_name();
		}

		return $reflection->newInstanceArgs(
			array_map( $this->resolve_parameter( ... ), $parameters )
		);
	}

	private function resolve_parameter( ReflectionParameter $parameter ): mixed {
		$type = $parameter->getType();
		if ( null === $type ) {
			return null;
		}

		if ( ! $type instanceof ReflectionNamedType ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal diagnostic; escaping belongs at the output boundary.
			throw new \Error( 'Core container cannot resolve union or intersection constructor parameter types.' );
		}

		if ( $type->isBuiltin() && $parameter->isDefaultValueAvailable() ) {
			return $parameter->getDefaultValue();
		}

		return $this->make( $type->getName() );
	}
}

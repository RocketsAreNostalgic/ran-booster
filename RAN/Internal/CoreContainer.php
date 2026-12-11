<?php

declare(strict_types=1);

namespace RAN\Internal;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Core's request-local composition mechanism.
 *
 * @internal This is not an extension API or a confidentiality boundary.
 */
final class CoreContainer {
	/** @var array<string, callable|object> */
	private array $services = array();

	/** @var array<string, true> */
	private array $shared = array();

	/** @var array<string, mixed> */
	private array $resolved = array();

	/**
	 * Register a service instance or factory; when $shared is true, a factory's result is memoized for this container's lifetime.
	 *
	 * @internal Core composition only; this is not an extension API.
	 *
	 * @param string          $alias    Service lookup key.
	 * @param callable|object $concrete Factory or instance.
	 */
	public function bind( $alias, $concrete, bool $shared = false ): void {
		$this->services[ $alias ] = $concrete;
		if ( $shared ) {
			$this->shared[ $alias ] = true;
		} else {
			unset( $this->shared[ $alias ] );
		}
		unset( $this->resolved[ $alias ] );
	}

	/**
	 * @internal Core composition only; this is not an extension API.
	 *
	 * @param string $alias Service alias or class name.
	 * @return mixed Factories may return any value; reflected services are objects.
	 */
	public function make( $alias ) {
		if ( array_key_exists( $alias, $this->resolved ) ) {
			return $this->resolved[ $alias ];
		}

		$concrete = $this->services[ $alias ] ?? null;
		if ( is_callable( $concrete ) ) {
			$instance = call_user_func_array( $concrete, array( $this ) );
			if ( isset( $this->shared[ $alias ] ) ) {
				$this->resolved[ $alias ] = $instance;
			}

			return $instance;
		}

		if ( is_object( $concrete ) ) {
			return $concrete;
		}

		return $this->resolve( $alias );
	}

	/**
	 * @param string $class_name Class name to resolve through reflection.
	 * @return object
	 */
	private function resolve( $class_name ) {
		if ( ! class_exists( $class_name ) && ! interface_exists( $class_name, false ) && ! trait_exists( $class_name, false ) ) {
			throw new \ReflectionException( 'The requested Core service class does not exist.' );
		}
		$reflection  = new ReflectionClass( $class_name );
		$constructor = $reflection->getConstructor();

		if ( ! $constructor ) {
			return new $class_name();
		}

		$params = $constructor->getParameters();
		if ( count( $params ) === 0 ) {
			return new $class_name();
		}

		$new_instance_params = array();
		foreach ( $params as $param ) {
			$type = $param->getType();
			if ( null === $type ) {
				$new_instance_params[] = null;
				continue;
			}

			if ( ! $type instanceof ReflectionNamedType ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Fixed internal diagnostic; escaping belongs at the output boundary.
				throw new \Error( 'Core container cannot resolve union or intersection constructor parameter types.' );
			}

			if ( $type->isBuiltin() && $param->isDefaultValueAvailable() ) {
				$new_instance_params[] = $param->getDefaultValue();
				continue;
			}

			$new_instance_params[] = $this->make( $type->getName() );
		}

		return $reflection->newInstanceArgs( $new_instance_params );
	}
}

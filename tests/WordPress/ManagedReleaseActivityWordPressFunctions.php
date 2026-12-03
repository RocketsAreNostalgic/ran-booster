<?php

declare(strict_types=1);

namespace RAN\WordPress;

if ( ! function_exists( __NAMESPACE__ . '\\maybe_serialize' ) ) {
	function maybe_serialize( mixed $value ): string {
		return serialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- This isolated double models WordPress option serialization.
	}
}

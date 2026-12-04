<?php

declare(strict_types=1);

if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	/**
	 * The tag walk of the WordPress HTML API that unit tests need: visit each tag, read a decoded attribute and test a class.
	 * WordPress's own class replaces this whenever it is loaded first.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- WordPress class identity is required by the host fixture contract.
	final class WP_HTML_Tag_Processor {

		/** @var list<\DOMElement> */
		private array $tags = array();

		private ?\DOMElement $tag = null;

		public function __construct( string $html ) {
			$document = new \DOMDocument();
			$document->loadHTML( '<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR | LIBXML_NOWARNING );
			$body = $document->getElementsByTagName( 'body' )->item( 0 );
			foreach ( null === $body ? array() : $body->getElementsByTagName( '*' ) as $element ) {
				$this->tags[] = $element;
			}
		}

		public function next_tag(): bool {
			$this->tag = array_shift( $this->tags );

			return null !== $this->tag;
		}

		public function get_attribute( string $name ): string|true|null {
			if ( null === $this->tag || ! $this->tag->hasAttribute( $name ) ) {
				return null;
			}

			$value = $this->tag->getAttribute( $name );

			return '' === $value ? true : $value;
		}

		public function has_class( string $name ): ?bool {
			if ( null === $this->tag ) {
				return null;
			}

			return in_array( $name, explode( ' ', (string) preg_replace( '/\s+/', ' ', $this->tag->getAttribute( 'class' ) ) ), true );
		}
	}
}

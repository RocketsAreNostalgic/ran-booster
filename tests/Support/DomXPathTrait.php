<?php
/**
 * Shared PHPUnit helpers for loading HTML markup into DOMXPath and querying elements.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Support;

use PHPUnit\Framework\Assert;

/** Loads HTML into DOMXPath and provides concise one-way XPath query and assertion helpers. */
trait DomXPathTrait {

	/**
	 * Load an HTML fragment or document as UTF-8 and return a DOMXPath bound to it.
	 */
	protected static function dom_xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument( '1.0', 'UTF-8' );
		$previous = libxml_use_internal_errors( true );
		try {
			Assert::assertTrue(
				$document->loadHTML(
					'<?xml encoding="utf-8" ?>' . $html,
					LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
				)
			);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return new \DOMXPath( $document );
	}

	/**
	 * Evaluate an XPath expression as a raw string.
	 */
	protected static function xpath_string( \DOMXPath $xpath, string $query, ?\DOMNode $context = null ): string {
		return (string) $xpath->evaluate( 'string(' . $query . ')', $context );
	}

	/**
	 * Evaluate an XPath expression as a trimmed string.
	 */
	protected static function xpath_text( \DOMXPath $xpath, string $query, ?\DOMNode $context = null ): string {
		return trim( self::xpath_string( $xpath, $query, $context ) );
	}

	/**
	 * Query an XPath expression and assert the first matched node is a DOMElement.
	 */
	protected static function xpath_element( \DOMXPath $xpath, string $query, ?\DOMNode $context = null ): \DOMElement {
		$nodes = $xpath->query( $query, $context );
		Assert::assertInstanceOf( \DOMNodeList::class, $nodes, 'Invalid XPath: ' . $query );
		$element = $nodes->item( 0 );
		Assert::assertInstanceOf( \DOMElement::class, $element, 'Expected element for XPath: ' . $query );

		return $element;
	}

	/**
	 * Assert that an XPath expression matches the expected number of nodes.
	 */
	protected static function assert_xpath_count( int $expected, \DOMXPath $xpath, string $query, string $message = '', ?\DOMNode $context = null ): void {
		Assert::assertSame(
			(float) $expected,
			$xpath->evaluate( 'count(' . $query . ')', $context ),
			'' !== $message ? $message : $query
		);
	}
}

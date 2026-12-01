<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Generator\Converters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Vendor\League\HTMLToMarkdown\Converter\ConverterInterface;
use Tclp\WpMarkdownForAgents\Vendor\League\HTMLToMarkdown\ElementInterface;

/**
 * Converts `<pre>` elements to fenced Markdown code blocks.
 *
 * Handles Gutenberg Code blocks (`pre.wp-block-code`), `<pre><code>` from
 * other sources (already fenced by the library's CodeConverter) and bare
 * `<pre>` such as the core Preformatted block. Every fence is followed by a
 * blank line so the next block starts its own line.
 *
 * @since  1.0.0
 * @package Tclp\WpMarkdownForAgents\Generator\Converters
 */
class CodeBlockConverter implements ConverterInterface {

	use ReadsDomNode;

	/**
	 * @return string[]
	 */
	public function getSupportedTags(): array {
		return array( 'pre' );
	}

	public function convert( ElementInterface $element ): string {
		$css_class = $element->getAttribute( 'class' ) ?? '';

		if ( ! str_contains( $css_class, 'wp-block-code' ) ) {
			return $this->convert_preformatted( $element );
		}

		$language = $this->extract_language( $css_class );
		$code     = $this->extract_code( $element );

		// Strip any existing fenced markers the default converter may have added.
		$code = preg_replace( '/^```[a-z]*\n/m', '', $code ) ?? $code;
		$code = preg_replace( '/\n```$/m', '', $code ) ?? $code;
		$code = trim( $code );

		return "\n```{$language}\n{$code}\n```\n\n";
	}

	/**
	 * Fence a `<pre>` that is not a Gutenberg Code block.
	 *
	 * @since  1.8.1
	 * @param  ElementInterface $element The pre element.
	 * @return string
	 */
	private function convert_preformatted( ElementInterface $element ): string {
		$value = trim( $element->getValue() );

		// A <code> child has already been fenced by the library's CodeConverter.
		if ( str_starts_with( $value, '```' ) && str_ends_with( $value, '```' ) ) {
			return "\n{$value}\n\n";
		}

		// Keep leading spaces on the first line: they are part of the layout.
		$text = trim( $this->extract_code( $element ), "\r\n" );
		if ( '' === trim( $text ) ) {
			return '';
		}

		// The fence must be longer than any run of backticks in the text.
		$longest = 0;
		if ( preg_match_all( '/`+/', $text, $runs ) ) {
			$longest = max( array_map( 'strlen', $runs[0] ) );
		}
		$fence = str_repeat( '`', max( 3, $longest + 1 ) );

		return "\n{$fence}\n{$text}\n{$fence}\n\n";
	}

	private function extract_language( string $css_class ): string {
		if ( preg_match( '/is-style-(\w+)/', $css_class, $matches ) ) {
			return $matches[1];
		}
		return '';
	}

	private function extract_code( ElementInterface $element ): string {
		$dom_node = $this->dom_node( $element );

		if ( $dom_node instanceof \DOMElement ) {
			$code = $this->text_with_line_breaks( $dom_node );
		} else {
			$code = wp_strip_all_tags( $element->getChildrenAsString() );
		}

		$code = html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return rtrim( $code );
	}

	/**
	 * Text content of an element, with each `<br>` kept as a line break.
	 *
	 * @since  1.8.1
	 * @param  \DOMElement $node The element.
	 * @return string
	 */
	private function text_with_line_breaks( \DOMElement $node ): string {
		$clone = $node->cloneNode( true );
		if ( ! $clone instanceof \DOMElement || null === $clone->ownerDocument ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
			return $node->textContent ?? ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
		}

		foreach ( iterator_to_array( $clone->getElementsByTagName( 'br' ) ) as $br ) {
			$br->parentNode?->replaceChild( $clone->ownerDocument->createTextNode( "\n" ), $br ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
		}

		return $clone->textContent ?? ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
	}
}

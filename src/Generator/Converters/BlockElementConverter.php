<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Generator\Converters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Vendor\League\HTMLToMarkdown\Converter\ConverterInterface;
use Tclp\WpMarkdownForAgents\Vendor\League\HTMLToMarkdown\ElementInterface;

/**
 * Puts block-level elements that have no Markdown equivalent on their own lines.
 *
 * Without this the library's default converter returns their text with no
 * separation, so neighbouring blocks run together: a caption merges with the
 * image before it, and a heading after a Details summary stops being a
 * heading. The element's content is kept as it is; only the separation
 * changes.
 *
 * @since  1.8.1
 * @package Tclp\WpMarkdownForAgents\Generator\Converters
 */
class BlockElementConverter implements ConverterInterface {

	use ReadsDomNode;

	/**
	 * @return string[]
	 */
	public function getSupportedTags(): array {
		return array(
			'address',
			'article',
			'aside',
			'dd',
			'details',
			'dialog',
			'dl',
			'dt',
			'fieldset',
			'figcaption',
			'figure',
			'footer',
			'form',
			'header',
			'hgroup',
			'main',
			'nav',
			'search',
			'section',
			'summary',
		);
	}

	public function convert( ElementInterface $element ): string {
		$markdown = trim( $element->getValue() );

		if ( '' === $markdown ) {
			return '';
		}

		$before = $this->follows_inline_content( $element ) ? "\n\n" : '';

		return $before . $markdown . "\n\n";
	}

	/**
	 * Whether the content before this element ends mid-line.
	 *
	 * Earlier siblings have already been converted to Markdown text, so a
	 * block before this one ends with a newline and an inline element such
	 * as an image does not.
	 *
	 * @since  1.8.1
	 * @param  ElementInterface $element The block element.
	 * @return bool
	 */
	private function follows_inline_content( ElementInterface $element ): bool {
		$node = $this->dom_node( $element );

		for ( $previous = $node?->previousSibling; null !== $previous; $previous = $previous->previousSibling ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
			$text = rtrim( $previous->textContent ?? '', " \t" ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOMNode API.
			if ( '' !== trim( $text ) ) {
				return ! str_ends_with( $text, "\n" );
			}
		}

		return false;
	}
}

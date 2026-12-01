<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Generator\Converters;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Vendor\League\HTMLToMarkdown\ElementInterface;

/**
 * Reads the live DOM node behind a library element.
 *
 * The library's Element keeps its node private and caches sibling links
 * when it is built, so it cannot see what earlier siblings have since been
 * converted to. Converters that need the live DOM read the node directly.
 *
 * @since  1.8.1
 * @package Tclp\WpMarkdownForAgents\Generator\Converters
 */
trait ReadsDomNode {

	/**
	 * The DOM node behind an element, or null if it cannot be read.
	 *
	 * @since  1.8.1
	 * @param  ElementInterface $element The library element.
	 * @return \DOMNode|null
	 */
	private function dom_node( ElementInterface $element ): ?\DOMNode {
		try {
			$node = ( new \ReflectionClass( $element ) )->getProperty( 'node' )->getValue( $element );
		} catch ( \ReflectionException $e ) {
			return null;
		}

		return $node instanceof \DOMNode ? $node : null;
	}
}

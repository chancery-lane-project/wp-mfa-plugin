<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Tests\Unit\Generator;

use PHPUnit\Framework\TestCase;
use Tclp\WpMarkdownForAgents\Generator\Converter;

/**
 * @covers \Tclp\WpMarkdownForAgents\Generator\Converter
 */
class ConverterTest extends TestCase {

    private Converter $converter;

    protected function setUp(): void {
        $this->converter = new Converter();
    }

    public function test_converts_paragraph(): void {
        $output = $this->converter->convert( '<p>Hello world</p>' );
        $this->assertStringContainsString( 'Hello world', $output );
    }

    public function test_converts_heading_to_atx_style(): void {
        $output = $this->converter->convert( '<h2>Section Title</h2>' );
        $this->assertStringContainsString( '## Section Title', $output );
    }

    public function test_converts_bold_to_double_asterisk(): void {
        $output = $this->converter->convert( '<p><strong>Bold text</strong></p>' );
        $this->assertStringContainsString( '**Bold text**', $output );
    }

    public function test_converts_emphasis_to_single_underscore(): void {
        $output = $this->converter->convert( '<p><em>Emphasised text</em></p>' );
        $this->assertStringContainsString( '_Emphasised text_', $output );
    }

    public function test_converts_link(): void {
        $output = $this->converter->convert( '<a href="https://example.com">Click here</a>' );
        $this->assertStringContainsString( '[Click here](https://example.com)', $output );
    }

    public function test_converts_unordered_list(): void {
        $output = $this->converter->convert( '<ul><li>Alpha</li><li>Beta</li></ul>' );
        $this->assertStringContainsString( '- Alpha', $output );
        $this->assertStringContainsString( '- Beta', $output );
    }

    public function test_decodes_html_entities(): void {
        $output = $this->converter->convert( '<p>Cats &amp; Dogs</p>' );
        $this->assertStringContainsString( 'Cats & Dogs', $output );
        $this->assertStringNotContainsString( '&amp;', $output );
    }

    public function test_image_followed_by_text_stays_inline(): void {
        $output = $this->converter->convert(
            '<p><img src="photo.jpg" alt="Photo">Some caption text</p>'
        );
        $this->assertSame( '![Photo](photo.jpg)Some caption text', trim( $output ) );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/55
     */
    public function test_linked_image_is_not_split(): void {
        $output = $this->converter->convert(
            '<p><a href="https://example.com"><img src="logo.png" alt="Logo"></a></p>'
        );
        $this->assertSame( '[![Logo](logo.png)](https://example.com)', trim( $output ) );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/55
     */
    public function test_image_followed_by_punctuation_is_not_split(): void {
        $output = $this->converter->convert(
            '<p>See <img src="chart.png" alt="Chart">. Next sentence.</p>'
        );
        $this->assertSame( 'See ![Chart](chart.png). Next sentence.', trim( $output ) );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/55
     */
    public function test_image_syntax_in_inline_code_is_unchanged(): void {
        $output = $this->converter->convert(
            '<p>Agents hit <code>![alt](src)</code> and nothing more.</p>'
        );
        $this->assertSame( 'Agents hit `![alt](src)` and nothing more.', trim( $output ) );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/55
     */
    public function test_image_syntax_in_code_block_is_unchanged(): void {
        $output = $this->converter->convert(
            '<pre><code class="language-md">![alt](src).</code></pre>'
        );
        $this->assertStringContainsString( "\n![alt](src).\n", $output );
        $this->assertStringNotContainsString( "![alt](src)\n\n", $output );
    }

    public function test_empty_string_returns_empty(): void {
        $output = $this->converter->convert( '' );
        $this->assertSame( '', trim( $output ) );
    }

    public function test_convert_with_post_passes_post_to_filters(): void {
        $post     = new \WP_Post( [ 'ID' => 1, 'post_title' => 'Test' ] );
        $received = [];

        $GLOBALS['_mock_apply_filters']['markdown_for_agents_pre_convert'] =
            static function ( $html, $filter_post ) use ( &$received ) {
                $received['pre'] = $filter_post;
                return $html;
            };
        $GLOBALS['_mock_apply_filters']['markdown_for_agents_post_convert'] =
            static function ( $markdown, $filter_post ) use ( &$received ) {
                $received['post'] = $filter_post;
                return $markdown;
            };

        $output = $this->converter->convert( '<p>Content</p>', $post );

        unset(
            $GLOBALS['_mock_apply_filters']['markdown_for_agents_pre_convert'],
            $GLOBALS['_mock_apply_filters']['markdown_for_agents_post_convert']
        );

        $this->assertStringContainsString( 'Content', $output );
        $this->assertSame( $post, $received['pre'] );
        $this->assertSame( $post, $received['post'] );
    }

    // -----------------------------------------------------------------------
    // TableConverter (registered on the environment)
    // -----------------------------------------------------------------------

    public function test_converts_table_to_gfm(): void {
        $html = '<table>'
            . '<thead><tr><th>Name</th><th>Role</th></tr></thead>'
            . '<tbody><tr><td>Ada</td><td>Engineer</td></tr>'
            . '<tr><td>Grace</td><td>Admiral</td></tr></tbody>'
            . '</table>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( '| Name | Role |', $output );
        $this->assertStringContainsString( '| --- | --- |', $output );
        $this->assertStringContainsString( '| Ada | Engineer |', $output );
        $this->assertStringContainsString( '| Grace | Admiral |', $output );
    }

    public function test_converts_table_caption_to_bold_text(): void {
        $html = '<table><caption>Team roster</caption>'
            . '<tr><th>Name</th></tr><tr><td>Ada</td></tr></table>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( '**Team roster**', $output );
    }

    // -----------------------------------------------------------------------
    // CodeBlockConverter (registered on the environment)
    // -----------------------------------------------------------------------

    public function test_converts_gutenberg_code_block_to_fenced_markdown(): void {
        $html = '<pre class="wp-block-code"><code>echo "hi";</code></pre>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( "```\necho \"hi\";\n```", $output );
    }

    public function test_gutenberg_code_block_language_from_style_class(): void {
        $html = '<pre class="wp-block-code is-style-php"><code>echo 1;</code></pre>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( "```php\necho 1;\n```", $output );
    }

    public function test_gutenberg_code_block_decodes_entities(): void {
        $html = '<pre class="wp-block-code"><code>if ( $a &lt; $b &amp;&amp; $b &gt; 0 )</code></pre>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( 'if ( $a < $b && $b > 0 )', $output );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/77
     */
    public function test_preformatted_block_without_code_is_fenced(): void {
        $html = '<pre class="wp-block-preformatted">keeps   its   spacing</pre>';

        $output = $this->converter->convert( $html );

        $this->assertSame( "```\nkeeps   its   spacing\n```", trim( $output ) );
    }

    public function test_preformatted_block_keeps_line_breaks_and_drops_inline_tags(): void {
        $html = '<pre class="wp-block-preformatted">line <strong>one</strong><br>line &amp; two</pre>';

        $output = $this->converter->convert( $html );

        $this->assertSame( "```\nline one\nline & two\n```", trim( $output ) );
    }

    public function test_preformatted_fence_is_longer_than_backticks_inside(): void {
        $html = '<pre>before ``` after</pre>';

        $output = $this->converter->convert( $html );

        $this->assertSame( "````\nbefore ``` after\n````", trim( $output ) );
    }

    /**
     * @see https://github.com/chancery-lane-project/wp-mfa-plugin/issues/76
     */
    public function test_paragraph_after_preformatted_starts_its_own_block(): void {
        $html = '<pre class="wp-block-preformatted">spacing</pre><p>Inline <code>x</code> sits.</p>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( "```\n\nInline `x` sits.", $output );
    }

    public function test_paragraph_after_non_gutenberg_code_block_starts_its_own_block(): void {
        $html = '<pre><code class="language-php">echo 1;</code></pre><p>After.</p>';

        $output = $this->converter->convert( $html );

        $this->assertSame( "```php\necho 1;\n```\n\nAfter.", trim( $output ) );
    }

    // -----------------------------------------------------------------------
    // Block-level elements without a Markdown equivalent (#76)
    // -----------------------------------------------------------------------

    public function test_heading_after_details_summary_stays_a_heading(): void {
        $html = '<details class="wp-block-details"><summary>Summary two</summary>'
            . '<h3 class="wp-block-heading">Inner heading</h3><p>Hidden.</p></details><p>After.</p>';

        $output = $this->converter->convert( $html );

        $this->assertSame( "Summary two\n\n### Inner heading\n\nHidden.\n\nAfter.", trim( $output ) );
    }

    public function test_figcaptions_images_and_buttons_are_separate_blocks(): void {
        $html = '<figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.org/v</div>'
            . '<figcaption class="wp-element-caption">Embed caption</figcaption></figure>'
            . '<figure class="wp-block-image"><img src="https://example.org/a.png" alt="Alt text"/>'
            . '<figcaption class="wp-element-caption">Image caption</figcaption></figure>'
            . '<div class="wp-block-buttons"><div class="wp-block-button">'
            . '<a class="wp-block-button__link" href="https://example.org/cta">CTA button</a></div></div>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( "Embed caption\n\n![Alt text](https://example.org/a.png)", $output );
        $this->assertStringContainsString( "![Alt text](https://example.org/a.png)\n\nImage caption", $output );
        $this->assertStringContainsString( "Image caption\n\n[CTA button](https://example.org/cta)", $output );
    }

    public function test_image_without_caption_is_separate_from_the_heading_after_it(): void {
        $html = '<figure class="wp-block-image size-large"><img src="/a.jpg" alt="A"/></figure>'
            . '<h2 class="wp-block-heading">Heading</h2>';

        $this->assertSame( "![A](/a.jpg)\n\n## Heading", trim( $this->converter->convert( $html ) ) );
    }

    public function test_images_without_captions_are_separate_blocks(): void {
        $html = '<figure class="wp-block-image size-large"><img src="/a.jpg" alt="A"/></figure>'
            . '<figure class="wp-block-image size-large"><img src="/b.jpg" alt="B"/></figure>'
            . '<p>Next paragraph.</p>';

        $this->assertSame( "![A](/a.jpg)\n\n![B](/b.jpg)\n\nNext paragraph.", trim( $this->converter->convert( $html ) ) );
    }

    public function test_table_caption_is_followed_by_a_blank_line(): void {
        $html = '<figure class="wp-block-table"><table><thead><tr><th>A</th></tr></thead>'
            . '<tbody><tr><td>1</td></tr></tbody></table>'
            . '<figcaption class="wp-element-caption">Table caption</figcaption></figure>'
            . '<pre class="wp-block-code"><code>echo 1;</code></pre>';

        $output = $this->converter->convert( $html );

        $this->assertStringContainsString( "Table caption\n\n", $output );
    }

    public function test_block_element_after_a_paragraph_adds_no_extra_blank_lines(): void {
        $output = $this->converter->convert( "<p>One.</p>\n<figure><figcaption>Cap</figcaption></figure>\n<p>Two.</p>" );

        $this->assertSame( "One.\n\nCap\n\nTwo.", trim( $output ) );
    }

    public function test_empty_block_element_adds_no_blank_lines(): void {
        $output = $this->converter->convert( '<p>One.</p><figure></figure><p>Two.</p>' );

        $this->assertSame( "One.\n\nTwo.", trim( $output ) );
    }

    // --- Link text stays inline ---

    public function test_card_link_wrapping_block_markup_stays_one_link(): void {
        // Card markup from a real theme: the whole card is one link.
        $html = <<<'HTML'
<a class="card" href="https://example.com/post/">
	<div class="card__banner">
		<img src="card.png" alt="" loading="lazy" />
		<span class="card__badge">Code</span>
	</div>
	<div class="card__content">
		<ul class="card__tags" role="list">
			<li>#code</li>
			<li>#ai</li>
		</ul>
		<h3 class="card__heading">
			All this used to be xsl:fields		</h3>
		<p class="card__excerpt">Chrome removes XSLT on 17 November.</p>
		<div class="card__footer">
			<p class="card__meta">Nov 2026 · 4 min read</p>
			<span aria-hidden="true">Read →</span>
		</div>
	</div>
</a>
HTML;

        $output = trim( $this->converter->convert( $html ) );

        $this->assertSame(
            '[![](card.png) Code \#code \#ai All this used to be xsl:fields Chrome removes XSLT on 17 November. Nov 2026 · 4 min read Read →](https://example.com/post/)',
            $output
        );
    }

    public function test_single_line_link_keeps_spaces_inside_brackets(): void {
        // Editors often leave the space inside the <a>; trimming it would glue words together.
        $output = $this->converter->convert( '<p>a material<a href="https://example.com/"> carbon footprint </a>threshold</p>' );

        $this->assertStringContainsString( 'a material[ carbon footprint ](https://example.com/)threshold', $output );
    }

    public function test_single_line_link_keeps_leading_number(): void {
        $output = $this->converter->convert( '<p><a href="#s1">1. Scope</a><br><a href="#s3">10) Termination</a></p>' );

        $this->assertStringContainsString( '[1. Scope](#s1)', $output );
        $this->assertStringContainsString( '[10) Termination](#s3)', $output );
    }

    public function test_single_line_link_keeps_leading_plus(): void {
        $output = $this->converter->convert( '<p><a href="https://example.com/">+ Add a clause</a></p>' );

        $this->assertStringContainsString( '[+ Add a clause](https://example.com/)', $output );
    }

    public function test_multi_line_link_keeps_numbers(): void {
        $output = $this->converter->convert(
            '<a href="https://example.com/"><h3>3. Governing law</h3><ol><li>First</li><li>Second</li></ol></a>'
        );

        $this->assertStringContainsString( '[3. Governing law 1. First 2. Second](https://example.com/)', $output );
    }

    public function test_link_with_line_break_keeps_number_after_break(): void {
        $output = $this->converter->convert( '<p><a href="https://example.com/">Schedule<br>2. Payment terms</a></p>' );

        $this->assertStringContainsString( '[Schedule 2. Payment terms](https://example.com/)', $output );
    }

    public function test_multi_line_link_moves_edge_spaces_outside_brackets(): void {
        $output = $this->converter->convert( '<p>Read<a href="https://example.com/"> the guide<br>today </a>now.</p>' );

        $this->assertStringContainsString( 'Read [the guide today](https://example.com/) now.', $output );
    }

    public function test_link_with_title_attribute_is_flattened(): void {
        $output = $this->converter->convert(
            '<a href="https://example.com/" title="Example"><h2>Heading</h2><p>Summary</p></a>'
        );

        $this->assertStringContainsString( '[Heading Summary](https://example.com/ "Example")', $output );
    }

    public function test_link_text_keeps_escaped_marker_characters(): void {
        $output = $this->converter->convert(
            '<a href="https://example.com/"><p>2024. A year</p><p>- not a list</p><p># not a heading</p></a>'
        );

        $this->assertStringContainsString( '2024\. A year', $output );
        $this->assertStringContainsString( '\- not a list', $output );
        $this->assertStringContainsString( '\# not a heading', $output );
    }

    public function test_link_without_href_is_left_alone(): void {
        $output = $this->converter->convert( '<a><h2>Heading</h2><p>Summary</p></a>' );

        $this->assertStringContainsString( '## Heading', $output );
    }
}

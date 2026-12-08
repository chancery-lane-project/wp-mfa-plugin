<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Tests\Unit\Generator;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Tclp\WpMarkdownForAgents\Generator\BundleGenerator;
use Tclp\WpMarkdownForAgents\Generator\ContentFilter;
use Tclp\WpMarkdownForAgents\Generator\Converter;
use Tclp\WpMarkdownForAgents\Generator\FieldResolver;
use Tclp\WpMarkdownForAgents\Generator\FileWriter;
use Tclp\WpMarkdownForAgents\Generator\FrontmatterBuilder;
use Tclp\WpMarkdownForAgents\Generator\Generator;
use Tclp\WpMarkdownForAgents\Generator\LinkRewriter;
use Tclp\WpMarkdownForAgents\Generator\TaxonomyArchiveGenerator;
use Tclp\WpMarkdownForAgents\Generator\YamlFormatter;

/**
 * @covers \Tclp\WpMarkdownForAgents\Generator\Generator
 */
class GeneratorTest extends TestCase {

    private string $base_dir;

    /** @var FrontmatterBuilder&MockObject */
    private FrontmatterBuilder $frontmatter_builder;

    /** @var ContentFilter&MockObject */
    private ContentFilter $content_filter;

    /** @var Converter&MockObject */
    private Converter $converter;

    /** @var YamlFormatter&MockObject */
    private YamlFormatter $yaml_formatter;

    /** @var FileWriter&MockObject */
    private FileWriter $file_writer;

    /** @var TaxonomyArchiveGenerator&MockObject */
    private TaxonomyArchiveGenerator $taxonomy_generator;

    private Generator $generator;

    private string $export_subdir;

    protected function setUp(): void {
        $this->export_subdir = 'wp-mfa-gen-' . uniqid();
        $this->base_dir      = sys_get_temp_dir() . '/' . $this->export_subdir;
        mkdir( $this->base_dir, 0755, true );

        // Point wp_upload_dir() basedir to sys_get_temp_dir() so
        // Options::get_export_base() resolves to $this->base_dir.
        $GLOBALS['_mock_upload_dir'] = [
            'basedir' => sys_get_temp_dir(),
            'baseurl' => 'https://example.com/wp-content/uploads',
        ];

        $this->frontmatter_builder = $this->createMock( FrontmatterBuilder::class );
        $this->content_filter      = $this->createMock( ContentFilter::class );
        $this->converter           = $this->createMock( Converter::class );
        $this->yaml_formatter      = $this->createMock( YamlFormatter::class );
        $this->file_writer         = $this->createMock( FileWriter::class );

        $GLOBALS['_mock_posts']        = [];
        $GLOBALS['_mock_post_meta']    = [];
        $GLOBALS['_mock_permalink']    = 'https://example.com/test/';
        $GLOBALS['_mock_post_objects'] = [];
        $GLOBALS['_mock_wp_query']     = null;
        $GLOBALS['_mock_post_ancestors'] = [];
        $GLOBALS['_mock_get_pages']      = [];
        $GLOBALS['_mock_hierarchical_types'] = [ 'page' ];

        $GLOBALS['_mock_object_taxonomies'] = [];
        $GLOBALS['_mock_terms']             = [];
        $GLOBALS['_mock_term_link']         = [];

        $this->taxonomy_generator    = $this->createMock( TaxonomyArchiveGenerator::class );
        $GLOBALS['_mock_post_terms'] = [];

        $this->generator = $this->make_generator();
    }

    protected function tearDown(): void {
        $this->remove_dir( $this->base_dir );
        unset( $GLOBALS['_mock_upload_dir'], $GLOBALS['_mock_apply_filters']['markdown_for_agents_export_path'] );
        $GLOBALS['_mock_post_ancestors'] = [];
        $GLOBALS['_mock_get_pages']      = [];
    }

    private function make_generator( array $options = [] ): Generator {
        $defaults = [
            'post_types' => [ 'post', 'page' ],
            'export_dir' => $this->export_subdir,
        ];
        return new Generator(
            array_merge( $defaults, $options ),
            $this->frontmatter_builder,
            $this->content_filter,
            $this->converter,
            $this->yaml_formatter,
            $this->file_writer,
            new FieldResolver()
        );
    }

    private function make_generator_with_taxonomy( array $options = [] ): Generator {
        $defaults = [
            'post_types'    => [ 'post', 'page' ],
            'export_dir'    => $this->export_subdir,
            'auto_generate' => true,
        ];
        return new Generator(
            array_merge( $defaults, $options ),
            $this->frontmatter_builder,
            $this->content_filter,
            $this->converter,
            $this->yaml_formatter,
            $this->file_writer,
            $this->createMock( FieldResolver::class ),
            $this->taxonomy_generator,
        );
    }

    private function make_generator_with_link_rewriter( array $options, ?LinkRewriter $link_rewriter ): Generator {
        $defaults = [
            'post_types' => [ 'post', 'page' ],
            'export_dir' => $this->export_subdir,
        ];
        return new Generator(
            array_merge( $defaults, $options ),
            $this->frontmatter_builder,
            $this->content_filter,
            $this->converter,
            $this->yaml_formatter,
            $this->file_writer,
            new FieldResolver(),
            null,
            $link_rewriter
        );
    }

    private function make_generator_with_real_file_writer(): Generator {
        return new Generator(
            [ 'post_types' => [ 'post', 'page' ], 'export_dir' => $this->export_subdir ],
            $this->frontmatter_builder,
            $this->content_filter,
            $this->converter,
            $this->yaml_formatter,
            new FileWriter( $this->base_dir ),
            new FieldResolver()
        );
    }

    private function touch_export( string $relative ): void {
        $path = $this->base_dir . '/' . $relative;
        if ( ! is_dir( dirname( $path ) ) ) {
            mkdir( dirname( $path ), 0755, true );
        }
        file_put_contents( $path, 'old' );
    }

    private function stub_pipeline(): void {
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
    }

    private function make_post( array $props = [] ): \WP_Post {
        return new \WP_Post( array_merge( [
            'ID'          => 1,
            'post_title'  => 'Test Post',
            'post_name'   => 'test-post',
            'post_type'   => 'post',
            'post_status' => 'publish',
            'post_content' => '<p>Hello</p>',
        ], $props ) );
    }

    // -----------------------------------------------------------------------
    // Content fields (#79)
    // -----------------------------------------------------------------------

    /**
     * The HTML body built for a post with the given Content fields list.
     *
     * Field values and labels come from $values and $labels; the post body
     * is '<p>Clause body</p>' unless $post_content is given.
     *
     * @param string[]              $content_fields Content fields list.
     * @param array<string, string> $values         Field path => value.
     * @param array<string, string> $labels         Field path => label.
     * @param string[]              $resolved       Receives each field path the resolver is asked for.
     */
    private function body_for_content_fields( array $content_fields, array $values, array $labels = [], string $post_content = '<p>Clause body</p>', array &$resolved = [] ): string {
        $resolver = $this->createMock( FieldResolver::class );
        $resolver->method( 'resolve' )->willReturnCallback(
            function ( int $post_id, string $path ) use ( $values, &$resolved ) {
                $resolved[] = $path;
                return $values[ $path ] ?? null;
            }
        );
        $resolver->method( 'resolve_label' )->willReturnCallback(
            fn ( int $post_id, string $path ) => $labels[ $path ] ?? null
        );

        $html = null;
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturnCallback(
            function ( string $input ) use ( &$html ): string {
                $html = $input;
                return $input;
            }
        );
        $this->converter->method( 'convert' )->willReturn( '' );

        $generator = new Generator(
            [
                'post_types'        => [ 'post' ],
                'export_dir'        => $this->export_subdir,
                'post_type_configs' => [ 'post' => [ 'content_fields' => $content_fields ] ],
            ],
            $this->frontmatter_builder,
            $this->content_filter,
            $this->converter,
            $this->yaml_formatter,
            $this->file_writer,
            $resolver
        );
        $generator->get_post_markdown( $this->make_post( [ 'post_content' => $post_content ] ) );

        return (string) $html;
    }

    public function test_content_fields_without_post_content_leave_the_body_out(): void {
        $html = $this->body_for_content_fields(
            [ 'drafting_notes' ],
            [ 'drafting_notes' => '<p>Notes</p>' ],
            [ 'drafting_notes' => 'Drafting notes' ]
        );

        $this->assertSame( "<h2>Drafting notes</h2>\n\n<p>Notes</p>", $html );
    }

    public function test_post_content_entry_keeps_the_body_before_the_fields(): void {
        $resolved = [];
        $html     = $this->body_for_content_fields(
            [ 'post_content', 'drafting_notes' ],
            [ 'drafting_notes' => '<p>Notes</p>' ],
            [ 'drafting_notes' => 'Drafting notes' ],
            '<p>Clause body</p>',
            $resolved
        );

        $this->assertSame( "<p>Clause body</p>\n\n<h2>Drafting notes</h2>\n\n<p>Notes</p>", $html );
        $this->assertSame( [ 'drafting_notes' ], $resolved, 'post_content is the post body, not a meta field.' );
    }

    public function test_post_content_entry_follows_the_list_order(): void {
        $html = $this->body_for_content_fields(
            [ 'summary', 'post_content' ],
            [ 'summary' => 'Short summary' ]
        );

        $this->assertSame( "<p>Short summary</p>\n\n<p>Clause body</p>", $html );
    }

    public function test_empty_post_body_adds_nothing(): void {
        $html = $this->body_for_content_fields(
            [ 'post_content', 'summary' ],
            [ 'summary' => '<p>Short summary</p>' ],
            [],
            ''
        );

        $this->assertSame( '<p>Short summary</p>', $html );
    }

    // -----------------------------------------------------------------------
    // generate_post()
    // -----------------------------------------------------------------------

    public function test_generate_post_calls_collaborators_in_order(): void {
        $post = $this->make_post();

        $this->frontmatter_builder->expects( $this->once() )
            ->method( 'build' )
            ->with( $post )
            ->willReturn( [ 'title' => 'Test Post' ] );

        $this->content_filter->expects( $this->once() )
            ->method( 'filter' )
            ->willReturn( '<p>Hello</p>' );

        $this->converter->expects( $this->once() )
            ->method( 'convert' )
            ->willReturn( 'Hello' );

        $this->yaml_formatter->expects( $this->once() )
            ->method( 'format' )
            ->willReturn( "---\ntitle: Test Post\n---\n" );

        $this->file_writer->expects( $this->once() )
            ->method( 'write' )
            ->willReturn( true );

        $result = $this->generator->generate_post( $post );

        $this->assertTrue( $result );
    }

    public function test_generate_post_skips_non_configured_post_type(): void {
        $post = $this->make_post( [ 'post_type' => 'product' ] );

        $this->file_writer->expects( $this->never() )->method( 'write' );

        $result = $this->generator->generate_post( $post );

        $this->assertFalse( $result );
    }

    public function test_generate_post_skips_non_published_post(): void {
        $post = $this->make_post( [ 'post_status' => 'draft' ] );

        $this->file_writer->expects( $this->never() )->method( 'write' );

        $result = $this->generator->generate_post( $post );

        $this->assertFalse( $result );
    }

    public function test_generate_post_skips_password_protected_post(): void {
        $post = $this->make_post( [ 'post_password' => 'secret' ] );

        $this->file_writer->expects( $this->never() )->method( 'write' );

        $result = $this->generator->generate_post( $post );

        $this->assertFalse( $result );
    }

    public function test_generate_post_skips_excluded_post(): void {
        $post = $this->make_post();
        $GLOBALS['_mock_post_meta'][1]['_markdown_for_agents_excluded'] = '1';

        $this->file_writer->expects( $this->never() )->method( 'write' );

        $result = $this->generator->generate_post( $post );

        $this->assertFalse( $result );
    }

    public function test_generate_post_fires_action_on_success(): void {
        $post = $this->make_post();

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )->willReturn( true );

        // do_action stub records fires; this test only confirms no exception.
        $result = $this->generator->generate_post( $post );
        $this->assertTrue( $result );
    }

    public function test_generate_post_returns_false_when_write_fails(): void {
        $post = $this->make_post();

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )->willReturn( false );

        $result = $this->generator->generate_post( $post );
        $this->assertFalse( $result );
    }

    // -----------------------------------------------------------------------
    // delete_post()
    // -----------------------------------------------------------------------

    public function test_delete_post_calls_file_writer_delete(): void {
        $post = $this->make_post();
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->once() )
            ->method( 'delete' )
            ->willReturn( true );

        $result = $this->generator->delete_post( 1 );
        $this->assertTrue( $result );
    }

    public function test_delete_post_returns_false_for_unknown_post(): void {
        $GLOBALS['_mock_post_objects'] = [];

        $result = $this->generator->delete_post( 999 );
        $this->assertFalse( $result );
    }

    // -----------------------------------------------------------------------
    // get_export_path()
    // -----------------------------------------------------------------------

    public function test_get_export_path_returns_expected_structure(): void {
        $post = $this->make_post( [
            'post_type' => 'post',
            'post_name' => 'my-slug',
        ] );

        $path = $this->generator->get_export_path( $post );

        $this->assertStringContainsString( 'post', $path );
        $this->assertStringContainsString( 'my-slug.md', $path );
    }

    public function test_get_export_path_accepts_filtered_path_in_new_directory(): void {
        $generator = $this->make_generator_with_real_file_writer();
        $wanted    = $this->base_dir . '/post/de/my-slug.md';

        $GLOBALS['_mock_apply_filters']['markdown_for_agents_export_path'] = fn() => $wanted;

        $this->assertDirectoryDoesNotExist( $this->base_dir . '/post/de' );
        $this->assertSame( $wanted, $generator->get_export_path( $this->make_post( [ 'post_name' => 'my-slug' ] ) ) );
    }

    public function test_get_export_path_rejects_filtered_path_outside_base(): void {
        $generator = $this->make_generator_with_real_file_writer();

        $GLOBALS['_mock_apply_filters']['markdown_for_agents_export_path'] = fn() => $this->base_dir . '/../elsewhere/my-slug.md';

        $this->assertSame(
            $this->base_dir . '/post/my-slug.md',
            $generator->get_export_path( $this->make_post( [ 'post_name' => 'my-slug' ] ) )
        );
    }

    public function test_get_export_path_nests_child_page_under_parent(): void {
        $GLOBALS['_mock_post_objects'][5]   = $this->make_post( [ 'ID' => 5, 'post_type' => 'page', 'post_name' => 'about' ] );
        $GLOBALS['_mock_post_ancestors'][1] = [ 5 ];

        $path = $this->generator->get_export_path( $this->make_post( [ 'post_type' => 'page', 'post_name' => 'team' ] ) );

        $this->assertSame( $this->base_dir . '/page/about/team.md', $path );
    }

    // -----------------------------------------------------------------------
    // on_post_updated()
    // -----------------------------------------------------------------------

    public function test_on_post_updated_ignores_unchanged_slug_and_parent(): void {
        $post = $this->make_post();

        $this->file_writer->expects( $this->never() )->method( 'delete' );

        $this->generator->on_post_updated( 1, $post, clone $post );
    }

    public function test_on_post_updated_deletes_old_file_after_rename(): void {
        $before = $this->make_post( [ 'post_name' => 'old-slug' ] );
        $after  = $this->make_post( [ 'post_name' => 'new-slug' ] );
        $this->touch_export( 'post/old-slug.md' );

        $this->file_writer->expects( $this->once() )
            ->method( 'delete' )
            ->with( $this->base_dir . '/post/old-slug.md' )
            ->willReturn( true );

        $GLOBALS['_mock_fired_actions'] = [];
        $this->generator->on_post_updated( 1, $after, $before );

        $this->assertSame(
            [ [ $this->base_dir . '/post/old-slug.md', 1 ] ],
            $GLOBALS['_mock_fired_actions']['markdown_for_agents_file_deleted'] ?? []
        );
    }

    public function test_on_post_updated_skips_trash(): void {
        $before = $this->make_post( [ 'post_name' => 'slug' ] );
        $after  = $this->make_post( [ 'post_name' => 'slug__trashed', 'post_status' => 'trash' ] );
        $this->touch_export( 'post/slug.md' );

        $this->file_writer->expects( $this->never() )->method( 'delete' );

        $this->generator->on_post_updated( 1, $after, $before );
    }

    public function test_on_post_updated_moves_descendants_of_renamed_parent(): void {
        $before = $this->make_post( [ 'ID' => 5, 'post_type' => 'page', 'post_name' => 'about' ] );
        $after  = $this->make_post( [ 'ID' => 5, 'post_type' => 'page', 'post_name' => 'about-us' ] );
        $child  = $this->make_post( [ 'ID' => 6, 'post_type' => 'page', 'post_name' => 'team', 'post_parent' => 5 ] );

        // The database already holds the new parent slug when post_updated fires.
        $GLOBALS['_mock_post_objects'][5]   = $after;
        $GLOBALS['_mock_post_ancestors'][6] = [ 5 ];
        $GLOBALS['_mock_get_pages'][5]      = [ $child ];

        $this->touch_export( 'page/about.md' );
        $this->touch_export( 'page/about/team.md' );

        $deleted = [];
        $this->file_writer->method( 'delete' )->willReturnCallback(
            function ( string $path ) use ( &$deleted ): bool {
                $deleted[] = $path;
                return true;
            }
        );
        $this->file_writer->expects( $this->once() )
            ->method( 'write' )
            ->with( $this->base_dir . '/page/about-us/team.md' )
            ->willReturn( true );
        $this->stub_pipeline();

        $this->generator->on_post_updated( 5, $after, $before );

        $this->assertSame(
            [ $this->base_dir . '/page/about.md', $this->base_dir . '/page/about/team.md' ],
            $deleted
        );
    }

    public function test_on_post_updated_publishing_draft_parent_spares_top_level_namesake(): void {
        // A draft parent has no slug until it is published.
        $before = $this->make_post( [ 'ID' => 5, 'post_type' => 'page', 'post_name' => '', 'post_status' => 'draft' ] );
        $after  = $this->make_post( [ 'ID' => 5, 'post_type' => 'page', 'post_name' => 'about' ] );
        $child  = $this->make_post( [ 'ID' => 6, 'post_type' => 'page', 'post_name' => 'team', 'post_parent' => 5 ] );

        $GLOBALS['_mock_post_objects'][5]   = $after;
        $GLOBALS['_mock_post_ancestors'][6] = [ 5 ];
        $GLOBALS['_mock_get_pages'][5]      = [ $child ];

        // A separate top-level page shares the child's slug.
        $this->touch_export( 'page/team.md' );
        $this->touch_export( 'page/5/team.md' );

        $deleted = [];
        $this->file_writer->method( 'delete' )->willReturnCallback(
            function ( string $path ) use ( &$deleted ): bool {
                $deleted[] = $path;
                return true;
            }
        );
        $this->file_writer->method( 'write' )->willReturn( true );
        $this->stub_pipeline();

        $this->generator->on_post_updated( 5, $after, $before );

        $this->assertNotContains( $this->base_dir . '/page/team.md', $deleted );
        $this->assertNotContains( $this->base_dir . '//team.md', $deleted );
        $this->assertContains( $this->base_dir . '/page/5/team.md', $deleted );
    }

    // -----------------------------------------------------------------------
    // on_save_post()
    // -----------------------------------------------------------------------

    public function test_on_save_post_generates_for_published_post(): void {
        $post = $this->make_post( [ 'post_status' => 'publish' ] );

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->expects( $this->once() )->method( 'write' )->willReturn( true );

        $this->generator->on_save_post( 1, $post );
    }

    public function test_on_save_post_deletes_for_trashed_post(): void {
        $post = $this->make_post( [ 'post_status' => 'trash' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->once() )->method( 'delete' )->willReturn( true );
        $this->file_writer->expects( $this->never() )->method( 'write' );

        $this->generator->on_save_post( 1, $post );
    }

    public function test_on_save_post_deletes_for_password_protected_published_post(): void {
        $post = $this->make_post( [ 'post_status' => 'publish', 'post_password' => 'secret' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->once() )->method( 'delete' )->willReturn( true );
        $this->file_writer->expects( $this->never() )->method( 'write' );

        $this->generator->on_save_post( 1, $post );
    }

    public function test_on_save_post_deletes_for_excluded_published_post(): void {
        $post = $this->make_post( [ 'post_status' => 'publish' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;
        $GLOBALS['_mock_post_meta'][1]['_markdown_for_agents_excluded'] = '1';

        $this->file_writer->expects( $this->once() )->method( 'delete' )->willReturn( true );
        $this->file_writer->expects( $this->never() )->method( 'write' );

        $this->generator->on_save_post( 1, $post );
    }

    // -----------------------------------------------------------------------
    // on_save_post — taxonomy archive regeneration
    // -----------------------------------------------------------------------

    public function test_on_save_post_regenerates_term_archives_for_published_post(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][1]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $post = new \WP_Post( ['ID' => 1, 'post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturnArgument( 0 );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( '' );
        $this->file_writer->method( 'write' )->willReturn( true );

        $this->taxonomy_generator->expects( $this->once() )
            ->method( 'generate_term' )
            ->with( $term );

        $gen = $this->make_generator_with_taxonomy();
        $gen->on_save_post( 1, $post );
    }

    public function test_on_save_post_does_not_regenerate_terms_when_auto_generate_disabled(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][1]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $post = new \WP_Post( ['ID' => 1, 'post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturnArgument( 0 );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( '' );
        $this->file_writer->method( 'write' )->willReturn( true );

        $this->taxonomy_generator->expects( $this->never() )->method( 'generate_term' );

        // auto_generate = false
        $gen = $this->make_generator_with_taxonomy( ['auto_generate' => false] );
        $gen->on_save_post( 1, $post );
    }

    public function test_on_save_post_deletes_for_scheduled_post(): void {
        $post = $this->make_post( [ 'post_status' => 'future' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->once() )->method( 'delete' )->willReturn( true );
        $this->file_writer->expects( $this->never() )->method( 'write' );

        $this->generator->on_save_post( 1, $post );
    }

    // -----------------------------------------------------------------------
    // on_transition_post_status()
    // -----------------------------------------------------------------------

    /**
     * @dataProvider non_public_status_provider
     */
    public function test_on_transition_deletes_when_leaving_publish( string $new_status ): void {
        $post = $this->make_post( [ 'post_status' => $new_status ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->once() )->method( 'delete' )->willReturn( true );

        $this->generator->on_transition_post_status( $new_status, 'publish', $post );
    }

    public function non_public_status_provider(): array {
        return [
            'private'       => [ 'private' ],
            'draft'         => [ 'draft' ],
            'pending'       => [ 'pending' ],
            'future'        => [ 'future' ],
            'custom status' => [ 'archived' ],
        ];
    }

    public function test_on_transition_does_not_delete_when_publishing(): void {
        $post = $this->make_post( [ 'post_status' => 'publish' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->never() )->method( 'delete' );

        $this->generator->on_transition_post_status( 'publish', 'draft', $post );
    }

    public function test_on_transition_ignores_newly_created_objects(): void {
        // Every save inserts a revision, which transitions new -> inherit.
        $post = $this->make_post( [ 'post_type' => 'revision', 'post_status' => 'inherit' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;

        $this->file_writer->expects( $this->never() )->method( 'delete' );

        $this->generator->on_transition_post_status( 'inherit', 'new', $post );
    }

    public function test_on_transition_refreshes_existing_term_archives_when_auto_generate_off(): void {
        $existing = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $missing  = new \WP_Term( ['term_id' => 11, 'taxonomy' => 'category', 'slug' => 'never-generated'] );
        $GLOBALS['_mock_post_terms'][1]['category'] = [ $existing, $missing ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $archive = $this->base_dir . '/news.md';
        file_put_contents( $archive, 'old' );

        $post = $this->make_post( [ 'post_status' => 'private' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;
        $this->file_writer->method( 'delete' )->willReturn( true );

        $this->taxonomy_generator->method( 'get_export_path' )
            ->willReturnCallback( fn ( \WP_Term $t ) => $this->base_dir . '/' . $t->slug . '.md' );
        $this->taxonomy_generator->expects( $this->once() )
            ->method( 'generate_term' )
            ->with( $existing );

        $gen = $this->make_generator_with_taxonomy( ['auto_generate' => false] );
        $gen->on_transition_post_status( 'private', 'publish', $post );
    }

    public function test_on_transition_leaves_term_archives_to_save_post_when_auto_generate_on(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][1]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $post = $this->make_post( [ 'post_status' => 'private' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;
        $this->file_writer->method( 'delete' )->willReturn( true );

        $this->taxonomy_generator->expects( $this->never() )->method( 'generate_term' );

        $gen = $this->make_generator_with_taxonomy();
        $gen->on_transition_post_status( 'private', 'publish', $post );
    }

    // -----------------------------------------------------------------------
    // on_save_post_cleanup()
    // -----------------------------------------------------------------------

    public function test_save_cleanup_refreshes_existing_term_archives_when_password_added(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][1]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $archive = $this->base_dir . '/news.md';
        file_put_contents( $archive, 'old' );

        $post = $this->make_post( [ 'post_status' => 'publish', 'post_password' => 'pw' ] );
        $GLOBALS['_mock_post_objects'][1] = $post;
        $this->file_writer->method( 'delete' )->willReturn( true );

        $this->taxonomy_generator->method( 'get_export_path' )->willReturn( $archive );
        $this->taxonomy_generator->expects( $this->once() )
            ->method( 'generate_term' )
            ->with( $term );

        $gen = $this->make_generator_with_taxonomy( ['auto_generate' => false] );
        $gen->on_save_post_cleanup( 1, $post );
    }

    // -----------------------------------------------------------------------
    // cache_post_terms / regenerate_term_archives_after_delete
    // -----------------------------------------------------------------------

    public function test_cache_and_regen_after_delete_regenerates_cached_terms(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][5]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $this->taxonomy_generator->expects( $this->once() )
            ->method( 'generate_term' )
            ->with( $term );

        $gen  = $this->make_generator_with_taxonomy();
        $post = new \WP_Post( ['ID' => 5, 'post_type' => 'post', 'post_status' => 'publish'] );

        $gen->cache_post_terms( 5 );
        $gen->regenerate_term_archives_after_delete( 5, $post );
    }

    public function test_cache_does_nothing_when_auto_generate_disabled(): void {
        $term = new \WP_Term( ['term_id' => 10, 'taxonomy' => 'category', 'slug' => 'news'] );
        $GLOBALS['_mock_post_terms'][5]['category'] = [ $term ];
        $GLOBALS['_mock_taxonomies'] = ['category' => 'category'];

        $this->taxonomy_generator->expects( $this->never() )->method( 'generate_term' );

        $gen  = $this->make_generator_with_taxonomy( ['auto_generate' => false] );
        $post = new \WP_Post( ['ID' => 5, 'post_type' => 'post'] );

        $gen->cache_post_terms( 5 );
        $gen->regenerate_term_archives_after_delete( 5, $post );
    }

    public function test_on_save_post_does_not_run_during_autosave(): void {
        define( 'DOING_AUTOSAVE', true );
        $post = $this->make_post();

        $this->file_writer->expects( $this->never() )->method( 'write' );
        $this->file_writer->expects( $this->never() )->method( 'delete' );

        $this->generator->on_save_post( 1, $post );
    }

    // -----------------------------------------------------------------------
    // generate_post_type()
    // -----------------------------------------------------------------------

    public function test_generate_post_type_returns_counts(): void {
        $post1 = $this->make_post( [ 'ID' => 1 ] );
        $post2 = $this->make_post( [ 'ID' => 2 ] );

        $GLOBALS['_mock_posts'] = [ $post1, $post2 ];

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( '' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )->willReturn( true );

        // Override get_posts to return nothing on the second call (end of pagination).
        $call = 0;
        $GLOBALS['_mock_posts_callback'] = function() use ( $post1, $post2, &$call ) {
            return $call++ === 0 ? [ $post1, $post2 ] : [];
        };

        $results = $this->generator->generate_post_type( 'post' );

        $this->assertArrayHasKey( 'success', $results );
        $this->assertArrayHasKey( 'failed', $results );
        $this->assertArrayHasKey( 'skipped', $results );
    }

    public function test_generate_post_type_counts_ineligible_as_skipped_not_failed(): void {
        // post1: eligible, write succeeds -> success.
        // post2: post_type not in options['post_types'] -> skipped (never written).
        // post3: eligible, write fails -> failed.
        $post1 = $this->make_post( [ 'ID' => 1, 'post_name' => 'a' ] );
        $post2 = $this->make_post( [ 'ID' => 2, 'post_name' => 'b', 'post_type' => 'event' ] );
        $post3 = $this->make_post( [ 'ID' => 3, 'post_name' => 'c' ] );

        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '<p>x</p>' );
        $this->converter->method( 'convert' )->willReturn( 'x' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );

        // Only eligible posts reach write(): post1 (true), then post3 (false).
        $this->file_writer->expects( $this->exactly( 2 ) )
            ->method( 'write' )
            ->willReturnOnConsecutiveCalls( true, false );

        // Batch size is 100, so a single page of 3 ends pagination ( 3 < 100 ).
        $GLOBALS['_mock_posts'] = [ $post1, $post2, $post3 ];

        $results = $this->generator->generate_post_type( 'post' );

        $this->assertSame( 1, $results['success'] );
        $this->assertSame( 1, $results['skipped'] );
        $this->assertSame( 1, $results['failed'] );
    }

    // -----------------------------------------------------------------------
    // Topics section (include_taxonomy_topics option)
    // -----------------------------------------------------------------------

    public function test_topics_section_appended_when_option_enabled(): void {
        $post = $this->make_post( ['ID' => 42] );

        $GLOBALS['_mock_object_taxonomies']['post'] = [
            'category' => (object) ['name' => 'category', 'label' => 'Categories'],
        ];
        $GLOBALS['_mock_terms'][42]['category'] = [
            new \WP_Term( ['term_id' => 1, 'slug' => 'news', 'name' => 'News', 'taxonomy' => 'category'] ),
        ];

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'Body content.' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator( ['include_taxonomy_topics' => true] );
        $gen->generate_post( $post );

        $expected_url = 'https://example.com/category/news/?output_format=md';
        $this->assertStringContainsString( '## Topics', $written );
        $this->assertStringContainsString( "[News]({$expected_url})", $written );
        $this->assertStringContainsString( 'Categories', $written );
    }

    public function test_topics_section_absent_when_option_disabled(): void {
        $post = $this->make_post( ['ID' => 42] );

        $GLOBALS['_mock_object_taxonomies']['post'] = [
            'category' => (object) ['name' => 'category', 'label' => 'Categories'],
        ];
        $GLOBALS['_mock_terms'][42]['category'] = [
            new \WP_Term( ['term_id' => 1, 'slug' => 'news', 'name' => 'News', 'taxonomy' => 'category'] ),
        ];

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'Body content.' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator( ['include_taxonomy_topics' => false] );
        $gen->generate_post( $post );

        $this->assertStringNotContainsString( '## Topics', $written );
    }

    public function test_topics_section_absent_when_no_terms(): void {
        $post = $this->make_post( ['ID' => 42] );

        $GLOBALS['_mock_object_taxonomies']['post'] = []; // no taxonomies

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'Body content.' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator( ['include_taxonomy_topics' => true] );
        $gen->generate_post( $post );

        $this->assertStringNotContainsString( '## Topics', $written );
    }

    public function test_topics_section_absent_when_taxonomy_has_no_assigned_terms(): void {
        $post = $this->make_post( ['ID' => 42] );

        $GLOBALS['_mock_object_taxonomies']['post'] = [
            'category' => (object) ['name' => 'category', 'label' => 'Categories'],
        ];
        // Taxonomy exists but post has no terms assigned (get_the_terms returns false)
        $GLOBALS['_mock_terms'][42] = []; // no terms for this post

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'Body content.' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator( ['include_taxonomy_topics' => true] );
        $gen->generate_post( $post );

        $this->assertStringNotContainsString( '## Topics', $written );
    }

    // -----------------------------------------------------------------------
    // get_post_markdown()
    // -----------------------------------------------------------------------

    public function test_get_post_markdown_returns_yaml_and_body(): void {
        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( ['title' => 'Test'] );
        $this->content_filter->method( 'filter' )->willReturn( '<p>Hello</p>' );
        $this->converter->method( 'convert' )->willReturn( 'Hello' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\ntitle: Test\n---\n" );

        $output = $this->generator->get_post_markdown( $post );

        $this->assertNotNull( $output );
        $this->assertStringContainsString( '---', $output );
        $this->assertStringContainsString( 'Hello', $output );
    }

    public function test_get_post_markdown_starts_the_body_with_the_title_as_h1(): void {
        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( ['title' => 'Fossil Free Future'] );
        $this->content_filter->method( 'filter' )->willReturn( '<h2>Keep it in the ground</h2>' );
        $this->converter->method( 'convert' )->willReturn( "## Keep it in the ground" );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\ntitle: Fossil Free Future\n---\n" );

        $output = $this->generator->get_post_markdown( $post );

        $this->assertSame(
            "---\ntitle: Fossil Free Future\n---\n\n# Fossil Free Future\n\n## Keep it in the ground",
            $output
        );
    }

    public function test_get_post_markdown_title_heading_is_one_line(): void {
        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( ['title' => "  Two\n lines  "] );
        $this->content_filter->method( 'filter' )->willReturn( '<p>Hello</p>' );
        $this->converter->method( 'convert' )->willReturn( 'Hello' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );

        $output = $this->generator->get_post_markdown( $post );

        $this->assertStringContainsString( "\n# Two lines\n\nHello", $output );
    }

    public function test_get_post_markdown_omits_the_heading_when_the_title_is_empty(): void {
        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        $this->frontmatter_builder->method( 'build' )->willReturn( ['title' => ''] );
        $this->content_filter->method( 'filter' )->willReturn( '<p>Hello</p>' );
        $this->converter->method( 'convert' )->willReturn( 'Hello' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );

        $output = $this->generator->get_post_markdown( $post );

        $this->assertSame( "---\n---\n\nHello", $output );
    }

    public function test_get_post_markdown_renders_content_against_the_permalink_request_uri(): void {
        // Simulates generation from the block editor's meta-box save request.
        $_SERVER['REQUEST_URI']       = '/wp-admin/post.php?post=115&action=edit&meta-box-loader=1&meta-box-loader-nonce=abc123';
        $GLOBALS['_mock_permalink']   = 'https://example.com/blog/hello/';
        $seen                         = null;
        $GLOBALS['_mock_apply_filters']['the_content'] = function ( $value ) use ( &$seen ) {
            $seen = $_SERVER['REQUEST_URI'];
            return $value;
        };

        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );
        $this->generator->get_post_markdown( $post );

        unset( $GLOBALS['_mock_apply_filters']['the_content'] );

        $this->assertSame( '/blog/hello/', $seen );
        $this->assertSame(
            '/wp-admin/post.php?post=115&action=edit&meta-box-loader=1&meta-box-loader-nonce=abc123',
            $_SERVER['REQUEST_URI'],
            'The original REQUEST_URI must be restored after rendering.'
        );
        unset( $_SERVER['REQUEST_URI'] );
    }

    public function test_get_post_markdown_restores_absent_request_uri(): void {
        // WP-CLI and cron runs have no REQUEST_URI at all.
        unset( $_SERVER['REQUEST_URI'] );
        $GLOBALS['_mock_permalink'] = 'https://example.com/';

        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );
        $this->generator->get_post_markdown( $post );

        $this->assertArrayNotHasKey( 'REQUEST_URI', $_SERVER );
    }

    public function test_get_post_markdown_restores_request_uri_when_rendering_throws(): void {
        $_SERVER['REQUEST_URI'] = '/wp-admin/post.php?post=1';
        $GLOBALS['_mock_apply_filters']['the_content'] = function () {
            throw new \RuntimeException( 'render failed' );
        };

        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        try {
            $this->generator->get_post_markdown( $post );
            $this->fail( 'Expected the render exception to propagate.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( '/wp-admin/post.php?post=1', $_SERVER['REQUEST_URI'] );
        } finally {
            unset( $GLOBALS['_mock_apply_filters']['the_content'], $_SERVER['REQUEST_URI'] );
        }
    }

    public function test_get_post_markdown_renders_content_with_the_post_as_global_post(): void {
        // WP-CLI and cron runs have no global post, so a shortcode that reads
        // get_the_ID() rendered against nothing.
        unset( $GLOBALS['post'], $GLOBALS['id'] );
        $seen = null;
        $GLOBALS['_mock_apply_filters']['the_content'] = function ( $value ) use ( &$seen ) {
            $seen = [ $GLOBALS['post'] ?? null, $GLOBALS['id'] ?? null ];
            return $value;
        };

        $post = $this->make_post( [ 'ID' => 174690, 'post_type' => 'post', 'post_status' => 'publish' ] );

        try {
            $this->generator->get_post_markdown( $post );
        } finally {
            unset( $GLOBALS['_mock_apply_filters']['the_content'] );
        }

        $this->assertSame( [ $post, 174690 ], $seen );
        $this->assertArrayNotHasKey( 'post', $GLOBALS, 'An absent global post must stay absent after rendering.' );
        $this->assertArrayNotHasKey( 'id', $GLOBALS );
        $this->assertArrayNotHasKey( 'pages', $GLOBALS );
    }

    public function test_get_post_markdown_restores_the_previous_global_post(): void {
        // An admin save or AJAX batch may already have a different global post.
        $previous         = $this->make_post( [ 'ID' => 7 ] );
        $GLOBALS['post']  = $previous;
        $GLOBALS['id']    = 7;
        $GLOBALS['pages'] = [ 'previous content' ];

        $post = $this->make_post( [ 'ID' => 8, 'post_type' => 'post', 'post_status' => 'publish' ] );

        try {
            $this->generator->get_post_markdown( $post );

            $this->assertSame( $previous, $GLOBALS['post'] );
            $this->assertSame( 7, $GLOBALS['id'] );
            $this->assertSame( [ 'previous content' ], $GLOBALS['pages'] );
        } finally {
            unset( $GLOBALS['post'], $GLOBALS['id'], $GLOBALS['pages'] );
        }
    }

    public function test_get_post_markdown_restores_the_global_post_when_rendering_throws(): void {
        $previous        = $this->make_post( [ 'ID' => 7 ] );
        $GLOBALS['post'] = $previous;
        $GLOBALS['_mock_apply_filters']['the_content'] = function () {
            throw new \RuntimeException( 'render failed' );
        };

        $post = $this->make_post( [ 'ID' => 8, 'post_type' => 'post', 'post_status' => 'publish' ] );

        try {
            $this->generator->get_post_markdown( $post );
            $this->fail( 'Expected the render exception to propagate.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( $previous, $GLOBALS['post'] );
            $this->assertArrayNotHasKey( 'id', $GLOBALS );
        } finally {
            unset( $GLOBALS['_mock_apply_filters']['the_content'], $GLOBALS['post'], $GLOBALS['id'], $GLOBALS['pages'] );
        }
    }

    /** Registers a stand-in WP_Embed's autoembed on the_content at core's priority 8. */
    private function register_mock_autoembed(): array {
        $GLOBALS['wp_embed'] = new class {
            public function autoembed( string $content ): string {
                return $content;
            }
        };
        $callback = [ $GLOBALS['wp_embed'], 'autoembed' ];
        add_filter( 'the_content', $callback, 8 );

        return $callback;
    }

    private function reset_mock_autoembed(): void {
        reset_mock_hooks();
        unset(
            $GLOBALS['wp_embed'],
            $GLOBALS['_mock_apply_filters']['the_content'],
            $GLOBALS['_mock_apply_filters']['markdown_for_agents_autoembed']
        );
    }

    public function test_get_post_markdown_removes_autoembed_while_rendering_and_restores_it(): void {
        $callback = $this->register_mock_autoembed();
        $during   = null;
        $GLOBALS['_mock_apply_filters']['the_content'] = function ( $value ) use ( $callback, &$during ) {
            $during = has_filter( 'the_content', $callback );
            return $value;
        };

        try {
            $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );
            $this->generator->get_post_markdown( $post );

            $this->assertFalse( $during, 'autoembed must not run during export rendering.' );
            $this->assertSame( 8, has_filter( 'the_content', $callback ), 'autoembed must be restored at its original priority.' );
        } finally {
            $this->reset_mock_autoembed();
        }
    }

    public function test_get_post_markdown_restores_autoembed_when_rendering_throws(): void {
        $callback = $this->register_mock_autoembed();
        $GLOBALS['_mock_apply_filters']['the_content'] = function () {
            throw new \RuntimeException( 'render failed' );
        };

        try {
            $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );
            $this->generator->get_post_markdown( $post );
            $this->fail( 'Expected the render exception to propagate.' );
        } catch ( \RuntimeException $e ) {
            $this->assertSame( 8, has_filter( 'the_content', $callback ) );
        } finally {
            $this->reset_mock_autoembed();
        }
    }

    public function test_get_post_markdown_keeps_autoembed_when_filter_opts_in(): void {
        $callback = $this->register_mock_autoembed();
        $during   = null;
        $seen_post = null;
        $GLOBALS['_mock_apply_filters']['markdown_for_agents_autoembed'] = function ( $value, $post ) use ( &$seen_post ) {
            $seen_post = $post;
            return true;
        };
        $GLOBALS['_mock_apply_filters']['the_content'] = function ( $value ) use ( $callback, &$during ) {
            $during = has_filter( 'the_content', $callback );
            return $value;
        };

        try {
            $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );
            $this->generator->get_post_markdown( $post );

            $this->assertSame( 8, $during );
            $this->assertSame( $post, $seen_post, 'The filter receives the post being rendered.' );
            $this->assertCount( 1, get_mock_filters()['the_content'], 'autoembed must not be registered twice.' );
        } finally {
            $this->reset_mock_autoembed();
        }
    }

    public function test_get_post_markdown_renders_without_a_global_wp_embed(): void {
        unset( $GLOBALS['wp_embed'] );
        $this->converter->method( 'convert' )->willReturn( 'Body' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );

        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'publish'] );

        $this->assertStringContainsString( 'Body', (string) $this->generator->get_post_markdown( $post ) );
    }

    public function test_get_post_markdown_returns_null_for_ineligible_post(): void {
        $post = $this->make_post( ['post_type' => 'post', 'post_status' => 'draft'] );

        $this->frontmatter_builder->expects( $this->never() )->method( 'build' );

        $output = $this->generator->get_post_markdown( $post );

        $this->assertNull( $output );
    }

    // -----------------------------------------------------------------------
    // Link rewriting
    // -----------------------------------------------------------------------

    public function test_rewrites_internal_links_to_markdown_page_urls(): void {
        $post = $this->make_post( ['ID' => 42] );

        $map = [ 'https://example.com/other-post/' => 'https://example.com/other-post/' ];
        $link_rewriter = new LinkRewriter(
            fn( string $url ): ?string => $map[ $url ] ?? null
        );

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'See [other post](https://example.com/other-post/).' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator_with_link_rewriter( [], $link_rewriter );
        $gen->generate_post( $post );

        $this->assertStringContainsString(
            '[other post](https://example.com/other-post/?output_format=md)',
            $written
        );
    }

    public function test_no_rewriter_injected_is_a_noop(): void {
        $post = $this->make_post( ['ID' => 42] );

        $written = '';
        $this->frontmatter_builder->method( 'build' )->willReturn( [] );
        $this->content_filter->method( 'filter' )->willReturn( '' );
        $this->converter->method( 'convert' )->willReturn( 'See [other post](https://example.com/other-post/).' );
        $this->yaml_formatter->method( 'format' )->willReturn( "---\n---\n" );
        $this->file_writer->method( 'write' )
            ->willReturnCallback( function ( string $path, string $content ) use ( &$written ): bool {
                $written = $content;
                return true;
            } );

        $gen = $this->make_generator_with_link_rewriter( [], null );
        $gen->generate_post( $post );

        $this->assertStringContainsString( '[other post](https://example.com/other-post/)', $written );
    }

    // -----------------------------------------------------------------------
    // write_manifests()
    // -----------------------------------------------------------------------

    public function test_write_manifests_saves_a_manifest_per_post_type(): void {
        $GLOBALS['_mock_posts'] = [ $this->make_post( [ 'post_type' => 'post' ] ) ];

        $this->file_writer->expects( $this->once() )
            ->method( 'write' )
            ->with( $this->stringContains( 'post/manifest.json' ) )
            ->willReturn( true );

        $result = $this->generator->write_manifests( $this->base_dir, [ 'post' ] );

        $this->assertTrue( $result );
    }

    // -----------------------------------------------------------------------
    // rebuild_bundle()
    // -----------------------------------------------------------------------

    public function test_rebuild_bundle_returns_disabled_and_never_builds_when_toggle_off(): void {
        $bundle = $this->createMock( BundleGenerator::class );
        $bundle->expects( $this->never() )->method( 'build' );

        $gen    = $this->make_generator( [ 'bundle_enabled' => false ] );
        $result = $gen->rebuild_bundle( $bundle );

        $this->assertSame( Generator::BUNDLE_DISABLED, $result['status'] );
        $this->assertTrue( $result['manifests_ok'] );
    }

    public function test_rebuild_bundle_skips_fresh_bundle_when_only_if_stale(): void {
        $bundle = $this->createMock( BundleGenerator::class );
        $bundle->method( 'is_stale' )->willReturn( false );
        $bundle->expects( $this->never() )->method( 'build' );
        $this->file_writer->expects( $this->never() )->method( 'write' );

        $gen    = $this->make_generator( [ 'bundle_enabled' => true ] );
        $result = $gen->rebuild_bundle( $bundle, true );

        $this->assertSame( Generator::BUNDLE_FRESH, $result['status'] );
    }

    public function test_rebuild_bundle_writes_manifests_before_building(): void {
        $GLOBALS['_mock_posts'] = [ $this->make_post( [ 'post_type' => 'post' ] ) ];

        $calls = [];

        $this->file_writer->method( 'write' )
            ->willReturnCallback( function () use ( &$calls ) {
                $calls[] = 'manifest';
                return true;
            } );

        $bundle = $this->createMock( BundleGenerator::class );
        $bundle->method( 'build' )
            ->willReturnCallback( function () use ( &$calls ) {
                $calls[] = 'build';
                return true;
            } );

        $gen    = $this->make_generator(
            [
                'bundle_enabled' => true,
                'post_types'     => [ 'post' ],
            ]
        );
        $result = $gen->rebuild_bundle( $bundle );

        $this->assertSame( Generator::BUNDLE_BUILT, $result['status'] );
        $this->assertTrue( $result['manifests_ok'] );
        $this->assertSame( 'manifest', $calls[0] );
        $this->assertSame( 'build', end( $calls ), 'build() must run after manifests are written' );
    }

    public function test_rebuild_bundle_reports_failed_build(): void {
        $this->file_writer->method( 'write' )->willReturn( true );

        $bundle = $this->createMock( BundleGenerator::class );
        $bundle->method( 'build' )->willReturn( false );

        $gen    = $this->make_generator(
            [
                'bundle_enabled' => true,
                'post_types'     => [ 'post' ],
            ]
        );
        $result = $gen->rebuild_bundle( $bundle );

        $this->assertSame( Generator::BUNDLE_FAILED, $result['status'] );
    }

    public function test_rebuild_bundle_still_builds_when_manifest_write_fails(): void {
        $GLOBALS['_mock_posts'] = [ $this->make_post( [ 'post_type' => 'post' ] ) ];

        $this->file_writer->method( 'write' )->willReturn( false );

        $bundle = $this->createMock( BundleGenerator::class );
        $bundle->expects( $this->once() )->method( 'build' )->willReturn( true );

        $gen    = $this->make_generator(
            [
                'bundle_enabled' => true,
                'post_types'     => [ 'post' ],
            ]
        );
        $result = $gen->rebuild_bundle( $bundle );

        $this->assertSame( Generator::BUNDLE_BUILT, $result['status'] );
        $this->assertFalse( $result['manifests_ok'] );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function remove_dir( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( scandir( $dir ) as $item ) {
            if ( '.' === $item || '..' === $item ) {
                continue;
            }
            $t = $dir . '/' . $item;
            is_dir( $t ) ? $this->remove_dir( $t ) : unlink( $t );
        }
        rmdir( $dir );
    }
}

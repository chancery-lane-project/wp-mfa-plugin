<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Tests\Unit\Negotiate;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Tclp\WpMarkdownForAgents\Negotiate\AgentDetector;
use Tclp\WpMarkdownForAgents\Negotiate\EarlyServer;
use Tclp\WpMarkdownForAgents\Negotiate\MarkdownResponder;
use Tclp\WpMarkdownForAgents\Stats\AccessLogger;
use Tclp\WpMarkdownForAgents\Stats\StatsRepository;

/**
 * @covers \Tclp\WpMarkdownForAgents\Negotiate\EarlyServer
 * @covers \Tclp\WpMarkdownForAgents\Negotiate\MarkdownResponder
 */
class EarlyServerTest extends TestCase {

    private string $base;

    /** @var AccessLogger&MockObject */
    private AccessLogger $logger;

    private mixed $previous_wpdb;

    protected function setUp(): void {
        // record_guard() reads the stored guard past the options cache. The
        // stub answers with the mocked option unless a test sets ->stored to
        // play another request having changed it.
        $this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
        $GLOBALS['wpdb']     = new class() {
            public string $options = 'wp_options';
            public mixed $stored   = null;

            public function prepare( string $query, mixed ...$args ): string {
                return $query;
            }

            public function get_var( string $query ): ?string {
                $value = $this->stored ?? $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] ?? null;

                return null === $value ? null : serialize( $value );
            }
        };

        $this->base   = sys_get_temp_dir() . '/' . uniqid( 'wp-mfa-early-', true );
        $this->logger = $this->createMock( AccessLogger::class );
        mkdir( $this->base, 0755, true );

        $GLOBALS['_mock_sent_headers'] = [];
        $GLOBALS['_mock_ob_buffers']   = [];
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = [ 'hooked' => [], 'checked' => 1 ];
        unset( $GLOBALS['_mock_readfile_path'], $GLOBALS['wp_filter'] );

        // Early serving runs at muplugins_loaded, before pluggable.php.
        $GLOBALS['_mock_before_pluggable'] = true;
    }

    protected function tearDown(): void {
        $this->remove_dir( $this->base );
        $GLOBALS['wpdb'] = $this->previous_wpdb;
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ], $GLOBALS['_mock_options']['show_on_front'], $GLOBALS['_mock_options']['page_for_posts'], $GLOBALS['wp_filter'], $GLOBALS['_mock_readfile_path'], $GLOBALS['_mock_before_pluggable'] );
    }

    // -----------------------------------------------------------------------
    // resolve()
    // -----------------------------------------------------------------------

    public function test_resolves_post_by_last_segment_when_permalink_matches(): void {
        $file = $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );

        $match = $this->server()->resolve( '/2026/10/a-post/' );

        $this->assertSame( realpath( $file ), $match['file'] );
        $this->assertSame( 42, $match['object_id'] );
        $this->assertSame( StatsRepository::OBJECT_POST, $match['object_type'] );
        $this->assertSame( 'https://example.com/2026/10/a-post/', $match['permalink'] );
    }

    public function test_matches_without_trailing_slash(): void {
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );

        $this->assertNotNull( $this->server()->resolve( '/2026/10/a-post' ) );
    }

    public function test_does_not_serve_a_file_whose_permalink_is_another_page(): void {
        // A date archive whose last segment is also a post's slug.
        $this->export( 'post/2006.md', 'https://example.com/2006/11/2006/', 'post', 7 );

        $this->assertNull( $this->server()->resolve( '/2006/' ) );
    }

    public function test_resolves_hierarchical_page_by_full_path(): void {
        $this->export( 'page/about/team.md', 'https://example.com/about/team/', 'page', 9 );

        $match = $this->server()->resolve( '/about/team/' );

        $this->assertSame( 9, $match['object_id'] );
    }

    public function test_resolves_child_of_hierarchical_post_type_under_its_rewrite_base(): void {
        // A hierarchical CPT exports a child to {type}/{parent}/{child}.md,
        // but its URL starts with the type's rewrite base.
        $this->export( 'city/lagos/trends.md', 'https://example.com/city/lagos/trends/', 'city', 21 );

        $match = $this->server( [ 'post_types' => [ 'post', 'page', 'city' ] ] )->resolve( '/city/lagos/trends/' );

        $this->assertSame( 21, $match['object_id'] );
    }

    public function test_resolves_child_under_a_rewrite_base_of_several_segments(): void {
        $this->export( 'report/5th-edition/blueprint.md', 'https://example.com/resources/reports/5th-edition/blueprint/', 'report', 33 );

        $match = $this->server( [ 'post_types' => [ 'post', 'page', 'report' ] ] )->resolve( '/resources/reports/5th-edition/blueprint/' );

        $this->assertSame( 33, $match['object_id'] );
    }

    public function test_children_with_the_same_slug_resolve_to_their_own_parent(): void {
        $this->export( 'city/lagos/trends.md', 'https://example.com/city/lagos/trends/', 'city', 21 );
        $this->export( 'city/london/trends.md', 'https://example.com/city/london/trends/', 'city', 22 );
        $this->export( 'city/trends.md', 'https://example.com/city/trends/', 'city', 20 );

        $server = $this->server( [ 'post_types' => [ 'post', 'page', 'city' ] ] );

        $this->assertSame( 22, $server->resolve( '/city/london/trends/' )['object_id'] );
        $this->assertSame( 21, $server->resolve( '/city/lagos/trends' )['object_id'] );
        $this->assertSame( 20, $server->resolve( '/city/trends/' )['object_id'] );
    }

    public function test_resolves_taxonomy_archive_from_its_directory(): void {
        $this->export( 'taxonomy/clause-type/green-leases.md', 'https://example.com/clause-type/green-leases/', 'taxonomy_archive', 0, 15 );

        $match = $this->server()->resolve( '/clause-type/green-leases/' );

        $this->assertSame( 15, $match['object_id'] );
        $this->assertSame( StatsRepository::OBJECT_TERM, $match['object_type'] );
    }

    public function test_ignores_post_types_that_are_not_enabled(): void {
        $this->export( 'product/a-thing.md', 'https://example.com/product/a-thing/', 'product', 3 );

        $this->assertNull( $this->server()->resolve( '/product/a-thing/' ) );
    }

    public function test_strips_the_home_path_for_nested_candidates(): void {
        $this->export( 'page/about/team.md', 'https://example.com/blog/about/team/', 'page', 9 );

        $this->assertNotNull( $this->server( [], '/blog' )->resolve( '/blog/about/team/' ) );
    }

    public function test_path_traversal_stays_inside_the_export_directory(): void {
        // A file one level above the export directory whose permalink matches
        // the traversal path, so only the realpath confinement can refuse it.
        // post/../../outside.md resolves to that file.
        // realpath() needs every directory on the way to exist.
        mkdir( $this->base . '/post', 0755, true );
        $outside = dirname( $this->base ) . '/outside.md';
        file_put_contents( $outside, "---\nwpid: 1\npermalink: \"https://example.com/../../outside\"\n---\n" );

        try {
            $this->assertNull( $this->server()->resolve( '/../../outside' ) );
            $this->assertNull( $this->server()->resolve( '/%2e%2e/%2e%2e/outside' ) );
        } finally {
            unlink( $outside );
        }
    }

    /**
     * @dataProvider multi_dot_paths
     */
    public function test_a_segment_with_several_dots_is_left_to_wordpress( string $path ): void {
        $this->assertFalse( $this->server()->maybe_serve( $path, 'GET', 'text/markdown', '', '' ) );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function multi_dot_paths(): array {
        return [
            'last segment'    => [ '/assets/others/City_Profile_Edinburgh_v.5_FINAL.pdf' ],
            'earlier segment' => [ '/2008/www.example.com/a-post/' ],
            'encoded dots'    => [ '/2008/www%2Eexample%2Ecom' ],
        ];
    }

    public function test_a_segment_with_one_dot_is_still_resolved(): void {
        $this->export( 'page/about.html.md', 'https://example.com/about.html', 'page', 9 );

        $this->assertSame( 9, $this->server()->resolve( '/about.html' )['object_id'] );
    }

    public function test_ignores_a_file_without_front_matter(): void {
        @mkdir( $this->base . '/post', 0755, true );
        file_put_contents( $this->base . '/post/plain.md', "# Plain\n" );

        $this->assertNull( $this->server()->resolve( '/2026/10/plain/' ) );
    }

    public function test_reads_long_front_matter_to_its_end(): void {
        @mkdir( $this->base . '/post', 0755, true );
        $padding = str_repeat( "excerpt_line: " . str_repeat( 'x', 90 ) . "\n", 100 ); // ~10 KB before the permalink.
        file_put_contents( $this->base . '/post/long.md', "---\ntype: post\nwpid: 5\n{$padding}permalink: \"https://example.com/2026/10/long/\"\n---\n\n# Long\n" );

        $this->assertSame( 5, $this->server()->resolve( '/2026/10/long/' )['object_id'] );
    }

    public function test_ignores_front_matter_that_never_closes(): void {
        @mkdir( $this->base . '/post', 0755, true );
        file_put_contents( $this->base . '/post/open.md', "---\ntype: post\nwpid: 5\npermalink: \"https://example.com/2026/10/open/\"\n\n# No closing marker\n" );

        $this->assertNull( $this->server()->resolve( '/2026/10/open/' ) );
    }

    public function test_a_directory_named_like_an_export_is_not_a_match(): void {
        mkdir( $this->base . '/post/odd.md', 0755, true );

        $this->assertNull( $this->server()->resolve( '/2026/10/odd/' ) );
    }

    public function test_root_path_is_never_resolved(): void {
        $this->assertNull( $this->server()->resolve( '/' ) );
    }

    public function test_the_posts_page_is_left_to_wordpress(): void {
        // WordPress shows the blog index there, not the page, so Negotiator
        // never serves the page's export at that URL.
        $this->export( 'page/blog.md', 'https://example.com/blog/', 'page', 12 );
        $GLOBALS['_mock_options']['show_on_front']  = 'page';
        $GLOBALS['_mock_options']['page_for_posts'] = 12;

        $this->assertNull( $this->server()->resolve( '/blog/' ) );
    }

    public function test_a_page_named_as_posts_page_is_served_while_the_front_page_shows_posts(): void {
        // page_for_posts is only used when the front page is a static page.
        $this->export( 'page/blog.md', 'https://example.com/blog/', 'page', 12 );
        $GLOBALS['_mock_options']['show_on_front']  = 'posts';
        $GLOBALS['_mock_options']['page_for_posts'] = 12;

        $this->assertSame( 12, $this->server()->resolve( '/blog/' )['object_id'] );
    }

    // -----------------------------------------------------------------------
    // maybe_serve()
    // -----------------------------------------------------------------------

    public function test_serves_with_shared_headers_and_logs_the_access(): void {
        $file = $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );

        $this->logger->expects( $this->once() )
            ->method( 'log_access' )
            ->with( 42, 'curl', 'query-param', StatsRepository::OBJECT_POST );

        $this->serve( '/2026/10/a-post/', 'GET', '', 'curl/8.0', 'md' );

        $this->assertSame( realpath( $file ), $GLOBALS['_mock_readfile_path'] );
        $this->assertContains( 'Content-Type: text/markdown; charset=utf-8', $GLOBALS['_mock_sent_headers'] );
        $this->assertContains( 'X-Markdown-Source: ' . EarlyServer::SOURCE, $GLOBALS['_mock_sent_headers'] );
        $this->assertContains( 'Link: <https://example.com/2026/10/a-post/>; rel="canonical"', $GLOBALS['_mock_sent_headers'] );
        $this->assertContains( 'Cache-Control: private, no-store, max-age=0', $GLOBALS['_mock_sent_headers'] );
    }

    public function test_head_request_is_served_but_not_counted(): void {
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );

        $this->logger->expects( $this->never() )->method( 'log_access' );

        $this->serve( '/2026/10/a-post/', 'HEAD', 'text/markdown', 'curl/8.0', '' );

        $this->assertArrayHasKey( '_mock_readfile_path', $GLOBALS );
    }

    public function test_stands_aside_until_the_guard_has_been_checked(): void {
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] );

        $this->assertFalse( $this->server()->maybe_serve( '/2026/10/a-post/', 'GET', '', '', 'md' ) );
        $this->assertSame( [], $GLOBALS['_mock_sent_headers'] );
    }

    public function test_stands_aside_while_a_guarded_filter_is_hooked(): void {
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = [ 'hooked' => [ 'markdown_for_agents_serve_enabled' ], 'checked' => 1 ];

        $this->assertFalse( $this->server()->maybe_serve( '/2026/10/a-post/', 'GET', '', '', 'md' ) );
    }

    public function test_stands_aside_when_the_request_does_not_ask_for_markdown(): void {
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );

        $this->assertFalse( $this->server()->maybe_serve( '/2026/10/a-post/', 'GET', 'text/html', 'Mozilla/5.0', '' ) );
    }

    public function test_stands_aside_when_no_export_matches(): void {
        $this->assertFalse( $this->server()->maybe_serve( '/2026/10/missing/', 'GET', 'text/markdown', '', '' ) );
    }

    public function test_stands_aside_at_once_when_a_must_use_plugin_hooks_a_filter_it_cannot_apply(): void {
        // Hooked at muplugins_loaded, so it is a must-use plugin's callback.
        $this->export( 'post/a-post.md', 'https://example.com/2026/10/a-post/', 'post', 42 );
        $this->hook( 'markdown_for_agents_serve_enabled', 1 );

        $this->assertFalse( $this->server()->maybe_serve( '/2026/10/a-post/', 'GET', '', '', 'md' ) );
    }

    // -----------------------------------------------------------------------
    // Guard
    // -----------------------------------------------------------------------

    public function test_record_guard_lists_filters_that_gained_callbacks(): void {
        $this->hook( 'markdown_for_agents_cache_headers', 1 );
        $before = EarlyServer::callback_counts();

        $this->hook( 'markdown_for_agents_cache_headers', 2 );
        $this->hook( 'get_canonical_url', 1 );
        EarlyServer::record_guard( $before, '/uploads/x', '/uploads/x' );

        $this->assertSame(
            [ 'markdown_for_agents_cache_headers', 'get_canonical_url' ],
            get_option( EarlyServer::GUARD_OPTION )['hooked']
        );
        $this->assertFalse( EarlyServer::guard_is_clear() );
    }

    public function test_must_use_plugin_callbacks_do_not_block(): void {
        // Already present at muplugins_loaded, so loaded on early requests too.
        $this->hook( 'markdown_for_agents_cache_headers', 1 );
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] );

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertTrue( EarlyServer::guard_is_clear() );
    }

    public function test_record_guard_leaves_an_unchanged_guard_alone(): void {
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = [ 'hooked' => [], 'checked' => 123 ];

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertSame( 123, get_option( EarlyServer::GUARD_OPTION )['checked'] );
    }

    /**
     * @dataProvider unapplied_filters
     */
    public function test_must_use_plugin_callbacks_on_filters_the_early_route_cannot_apply_block( string $hook ): void {
        $this->hook( $hook, 1 );
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] );

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertSame( [ $hook ], get_option( EarlyServer::GUARD_OPTION )['hooked'] );
    }

    /** @return array<string, array{string}> */
    public static function unapplied_filters(): array {
        $cases = [];
        foreach ( EarlyServer::UNAPPLIED_FILTERS as $hook ) {
            $cases[ $hook ] = [ $hook ];
        }

        return $cases;
    }

    public function test_serve_post_types_filter_is_guarded(): void {
        $this->assertContains( 'markdown_for_agents_serve_post_types', EarlyServer::GUARDED_FILTERS );
    }

    public function test_a_hooked_filter_stays_recorded_when_a_later_request_does_not_see_it(): void {
        // A plugin that hooks a filter only for some visitors must not have it
        // cleared by another visitor's request.
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = [ 'hooked' => [ 'markdown_for_agents_cache_headers' ], 'checked' => 123 ];

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertSame( [ 'markdown_for_agents_cache_headers' ], get_option( EarlyServer::GUARD_OPTION )['hooked'] );
        $this->assertSame( 123, get_option( EarlyServer::GUARD_OPTION )['checked'] );
    }

    public function test_an_export_directory_moved_after_must_use_plugins_blocks(): void {
        // A regular plugin filtering upload_dir: the early route would read
        // the export directory from the wrong place.
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] );

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/var/www/wp-content/uploads/wp-mfa-exports', '/srv/media/wp-mfa-exports' );

        $this->assertSame( [ 'upload_dir' ], get_option( EarlyServer::GUARD_OPTION )['hooked'] );
    }

    public function test_reset_guard_switches_early_serving_off_until_the_next_check(): void {
        EarlyServer::reset_guard();

        $guard = get_option( EarlyServer::GUARD_OPTION );
        $this->assertArrayNotHasKey( 'hooked', $guard );
        $this->assertNotSame( '', EarlyServer::guard_token( $guard ) );
        $this->assertFalse( EarlyServer::guard_is_clear() );
    }

    public function test_each_reset_has_its_own_token(): void {
        EarlyServer::reset_guard();
        $first = EarlyServer::guard_token( get_option( EarlyServer::GUARD_OPTION ) );
        EarlyServer::reset_guard();

        $this->assertNotSame( $first, EarlyServer::guard_token( get_option( EarlyServer::GUARD_OPTION ) ) );
    }

    public function test_the_first_full_request_after_a_reset_records_the_guard_and_keeps_the_token(): void {
        EarlyServer::reset_guard();
        $token = EarlyServer::guard_token( get_option( EarlyServer::GUARD_OPTION ) );

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x', $token );

        $this->assertTrue( EarlyServer::guard_is_clear() );
        $this->assertSame( $token, EarlyServer::guard_token( get_option( EarlyServer::GUARD_OPTION ) ) );
    }

    public function test_a_request_that_started_before_a_reset_does_not_record_what_it_saw(): void {
        // The request loaded the old plugins and still has the old guard in
        // its options cache; another request has reset the stored one since.
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = [ 'reset' => 'old' ];
        $GLOBALS['wpdb']->stored                               = [ 'reset' => 'new' ];

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x', 'old' );

        $this->assertSame( [ 'reset' => 'old' ], get_option( EarlyServer::GUARD_OPTION ) );
        $this->assertFalse( EarlyServer::guard_is_clear() );
    }

    public function test_a_reset_of_a_guard_that_had_no_token_is_seen_too(): void {
        $GLOBALS['wpdb']->stored = [ 'reset' => 'new' ];

        $this->hook( 'get_canonical_url', 1 );
        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x', '' );

        $this->assertSame( [ 'hooked' => [], 'checked' => 1 ], get_option( EarlyServer::GUARD_OPTION ) );
    }

    public function test_record_guard_adds_to_what_another_request_has_stored(): void {
        unset( $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] );
        $GLOBALS['wpdb']->stored = [ 'hooked' => [ 'markdown_for_agents_cache_headers' ], 'checked' => 1 ];

        $this->hook( 'get_canonical_url', 1 );
        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertSame( [ 'markdown_for_agents_cache_headers', 'get_canonical_url' ], get_option( EarlyServer::GUARD_OPTION )['hooked'] );
    }

    /**
     * @dataProvider malformed_guards
     * @param mixed $guard
     */
    public function test_record_guard_repairs_a_guard_without_a_valid_list( $guard ): void {
        // A bad import or manual edit would otherwise keep early serving off
        // until someone deleted the option.
        $GLOBALS['_mock_options'][ EarlyServer::GUARD_OPTION ] = $guard;
        $this->assertFalse( EarlyServer::guard_is_clear() );

        EarlyServer::record_guard( EarlyServer::callback_counts(), '/uploads/x', '/uploads/x' );

        $this->assertTrue( EarlyServer::guard_is_clear() );
    }

    /** @return array<string, array{mixed}> */
    public static function malformed_guards(): array {
        return [
            'no list'       => [ [ 'checked' => 123 ] ],
            'null list'     => [ [ 'hooked' => null ] ],
            'list a string' => [ [ 'hooked' => '', 'checked' => 123 ] ],
            'not an array'  => [ 'yes' ],
        ];
    }

    // -----------------------------------------------------------------------
    // has_other_query_vars()
    // -----------------------------------------------------------------------

    public function test_only_output_format_may_be_in_the_query_string(): void {
        $this->assertFalse( EarlyServer::has_other_query_vars( [] ) );
        $this->assertFalse( EarlyServer::has_other_query_vars( [ 'output_format' => 'md' ] ) );
        // WordPress would run a search, show another post or a preview.
        $this->assertTrue( EarlyServer::has_other_query_vars( [ 'output_format' => 'md', 's' => 'climate' ] ) );
        $this->assertTrue( EarlyServer::has_other_query_vars( [ 'p' => '7' ] ) );
        $this->assertTrue( EarlyServer::has_other_query_vars( [ 'preview' => 'true' ] ) );
    }

    // -----------------------------------------------------------------------
    // is_front_end_path()
    // -----------------------------------------------------------------------

    public function test_front_end_paths(): void {
        $this->assertTrue( EarlyServer::is_front_end_path( '/2026/10/a-post/', '' ) );
        $this->assertTrue( EarlyServer::is_front_end_path( '/blog/a-post/', '/blog' ) );
        $this->assertFalse( EarlyServer::is_front_end_path( '/wp-json/wp/v2/posts', '' ) );
        $this->assertFalse( EarlyServer::is_front_end_path( '/blog/wp-json/wp/v2/posts', '/blog' ) );
        $this->assertFalse( EarlyServer::is_front_end_path( '/blog/wp-admin/', '/blog' ) );
        $this->assertFalse( EarlyServer::is_front_end_path( '/xmlrpc.php', '' ) );
    }

    // -----------------------------------------------------------------------
    // MarkdownResponder::access_method()
    // -----------------------------------------------------------------------

    public function test_access_method_precedence(): void {
        $detector = new AgentDetector( [ 'ua_force_enabled' => true, 'ua_agent_strings' => [ 'GPTBot' ] ] );

        $this->assertSame( 'query-param', MarkdownResponder::access_method( $detector, 'text/markdown', 'GPTBot/1.2', 'md' ) );
        $this->assertSame( 'query-param', MarkdownResponder::access_method( $detector, '', '', 'markdown' ) );
        $this->assertSame( 'accept-header', MarkdownResponder::access_method( $detector, 'text/markdown', 'GPTBot/1.2', '' ) );
        $this->assertSame( 'ua', MarkdownResponder::access_method( $detector, 'text/html', 'GPTBot/1.2', '' ) );
        $this->assertNull( MarkdownResponder::access_method( $detector, 'text/html', 'Mozilla/5.0', 'html' ) );
    }

    public function test_user_agent_trigger_respects_ua_force_enabled(): void {
        $detector = new AgentDetector( [ 'ua_force_enabled' => false, 'ua_agent_strings' => [ 'GPTBot' ] ] );

        $this->assertNull( MarkdownResponder::access_method( $detector, '', 'GPTBot/1.2', '' ) );
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /** @param array<string, mixed> $options */
    private function server( array $options = [], string $home_path = '' ): EarlyServer {
        $merged   = array_merge( [ 'post_types' => [ 'post', 'page' ], 'ua_force_enabled' => false, 'ua_agent_strings' => [] ], $options );
        $detector = new AgentDetector( $merged );

        return new EarlyServer( $merged, $detector, new MarkdownResponder( $detector, $this->logger ), $this->base, $home_path );
    }

    private function serve( string $path, string $method, string $accept, string $ua, string $format ): void {
        try {
            $this->server()->maybe_serve( $path, $method, $accept, $ua, $format );
            $this->fail( 'Expected the file to be sent.' );
        } catch ( \RuntimeException $e ) {
            $this->assertStringStartsWith( 'readfile_mock:', $e->getMessage() );
        }
    }

    private function export( string $relative, string $permalink, string $type, int $wpid, int $term_id = 0 ): string {
        $file = $this->base . '/' . $relative;
        @mkdir( dirname( $file ), 0755, true );
        $id_line = 'taxonomy_archive' === $type ? "term_id: {$term_id}" : "wpid: {$wpid}";
        file_put_contents( $file, "---\ntitle: Test\ntype: {$type}\n{$id_line}\npermalink: \"{$permalink}\"\n---\n\n# Test\n" );

        return $file;
    }

    private function hook( string $hook, int $count ): void {
        $GLOBALS['wp_filter'][ $hook ] = (object) [ 'callbacks' => [ 10 => array_fill( 0, $count, [ 'function' => 'strlen', 'accepted_args' => 1 ] ) ] ];
    }

    private function remove_dir( string $dir ): void {
        if ( ! is_dir( $dir ) ) {
            return;
        }
        foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST ) as $item ) {
            $item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
        }
        rmdir( $dir );
    }
}

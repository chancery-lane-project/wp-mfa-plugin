<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Tests\Unit\CLI;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tclp\WpMarkdownForAgents\CLI\Commands;
use Tclp\WpMarkdownForAgents\Core\NeedsRegenTracker;
use Tclp\WpMarkdownForAgents\Core\Options;
use Tclp\WpMarkdownForAgents\Generator\Generator;

/**
 * Covers `wp markdown-agents generate` without --post-id or --incremental:
 * the progress bar, resuming an interrupted run, the regenerate notice,
 * failed-post reporting, timings and --sleep.
 *
 * @covers \Tclp\WpMarkdownForAgents\CLI\Commands::generate
 */
class GenerateCommandTest extends TestCase {

	/** @var Generator&MockObject */
	private Generator $generator;

	private \wpdb $wpdb;

	private mixed $previous_wpdb;

	private string $uploads;

	protected function setUp(): void {
		reset_mock_wp_cli_warnings();
		reset_mock_options();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->wpdb          = new \wpdb();
		$GLOBALS['wpdb']     = $this->wpdb;

		$this->uploads               = sys_get_temp_dir() . '/mfa-generate-test-' . uniqid();
		$GLOBALS['_mock_upload_dir'] = [
			'basedir' => $this->uploads,
			'baseurl' => 'https://example.com/wp-content/uploads',
		];

		$GLOBALS['_mock_post_objects'] = [];
		$GLOBALS['_mock_post_meta']    = [];
		$GLOBALS['_mock_post_counts']  = [];
		$GLOBALS['_mock_transients']   = [];
		$GLOBALS['_mock_usleeps']      = [];

		$this->generator = $this->createMock( Generator::class );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $GLOBALS['_mock_upload_dir'] );
		$this->remove_dir( $this->uploads );
		reset_mock_wp_cli_warnings();
		reset_mock_options();
	}

	public function test_progress_bar_counts_published_posts_and_ticks_each_one(): void {
		$this->given_posts( 'post', [ 3, 7 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [] );

		$this->assertSame(
			[
				[
					'message'  => 'Generating post',
					'total'    => 2,
					'ticks'    => 2,
					'finished' => true,
				],
			],
			$GLOBALS['_mock_progress_bars']
		);
	}

	public function test_walks_posts_one_at_a_time_by_id_cursor(): void {
		$this->given_posts( 'post', [ 3, 7 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [] );

		$this->assertSame( [ [ 'post', 0, 1 ], [ 'post', 3, 1 ], [ 'post', 7, 1 ] ], $this->id_query_args() );
	}

	public function test_failed_post_is_named_and_run_continues(): void {
		$this->given_posts( 'post', [ 3, 7 ] );
		$this->generator->method( 'generate_post' )->willReturnCallback(
			static function ( \WP_Post $post ): bool {
				if ( 3 === $post->ID ) {
					throw new \RuntimeException( 'Shortcode exploded' );
				}
				return true;
			}
		);

		$this->commands( [ 'post' ] )->generate( [], [] );

		$this->assertContains( 'post 3: Shortcode exploded', get_mock_wp_cli_warnings() );
		$this->assertContains( 'success: post: 1 generated, 0 skipped, 1 failed.', get_mock_wp_cli_logs() );
	}

	public function test_reports_average_and_slowest_posts(): void {
		$this->given_posts( 'post', [ 3, 7 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [] );

		$timing = $this->log_starting( 'post: ' );
		$this->assertNotNull( $timing );
		$this->assertMatchesRegularExpression( '/^post: \d+\.\d{2}s per post on average\. Slowest: (3|7) \(\d+\.\d{2}s\), (3|7) \(\d+\.\d{2}s\)\.$/', $timing );
	}

	public function test_clears_regenerate_notice_for_finished_type_only(): void {
		$GLOBALS['_mock_transients'][ NeedsRegenTracker::TRANSIENT ] = [ 'post', 'page' ];
		$this->given_posts( 'post', [ 3 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post', 'page' ] )->generate( [], [ 'post-type' => 'post' ] );

		$this->assertSame( [ 'page' ], $GLOBALS['_mock_transients'][ NeedsRegenTracker::TRANSIENT ] );
	}

	public function test_saves_its_position_while_running(): void {
		$ids = range( 1, 12 );
		$this->given_posts( 'post', $ids );

		$saved = null;
		$this->generator->method( 'generate_post' )->willReturnCallback(
			static function ( \WP_Post $post ) use ( &$saved ): bool {
				if ( 12 === $post->ID ) {
					$saved = get_option( 'markdown_for_agents_cli_run' );
				}
				return true;
			}
		);

		$this->commands( [ 'post' ] )->generate( [], [] );

		$this->assertIsArray( $saved, 'A run in progress should be recorded.' );
		$this->assertSame( [ 'post' ], $saved['types'] );
		$this->assertSame( 'post', $saved['type'] );
		$this->assertSame( 10, $saved['cursor'], 'Position is saved every 10 posts.' );
		$this->assertFalse( get_option( 'markdown_for_agents_cli_run' ), 'A finished run is forgotten.' );
	}

	public function test_resumes_an_interrupted_run_after_its_last_saved_post(): void {
		update_option(
			'markdown_for_agents_cli_run',
			[
				'version' => MARKDOWN_FOR_AGENTS_VERSION,
				'started' => time(),
				'types'  => [ 'post', 'page' ],
				'since'  => 100,
				'done'   => [ 'post' ],
				'type'   => 'page',
				'cursor' => 40,
				'failed' => 0,
			]
		);
		$this->given_posts( 'page', [ 41, 42 ] );
		$this->wpdb->mock_get_var = '2';
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post', 'page' ] )->generate( [], [] );

		$this->assertSame( [ [ 'page', 40, 1 ], [ 'page', 41, 1 ], [ 'page', 42, 1 ] ], $this->id_query_args() );
		$this->assertSame( 'Generating page (resumed)', $GLOBALS['_mock_progress_bars'][0]['message'] );
		$this->assertSame( 2, $GLOBALS['_mock_progress_bars'][0]['total'] );
		$this->assertCount( 1, $GLOBALS['_mock_progress_bars'], 'The finished post type is not walked again.' );
		$this->assertNotNull( $this->log_starting( 'Resuming an interrupted run' ) );
	}

	public function test_force_starts_again_from_the_first_post(): void {
		update_option(
			'markdown_for_agents_cli_run',
			[
				'version' => MARKDOWN_FOR_AGENTS_VERSION,
				'started' => time(),
				'types'  => [ 'post' ],
				'since'  => 100,
				'done'   => [],
				'type'   => 'post',
				'cursor' => 40,
				'failed' => 0,
			]
		);
		$this->given_posts( 'post', [ 41 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [ 'force' => true ] );

		$this->assertSame( [ [ 'post', 0, 1 ], [ 'post', 41, 1 ] ], $this->id_query_args() );
		$this->assertSame( 'Generating post', $GLOBALS['_mock_progress_bars'][0]['message'] );
	}

	public function test_run_for_different_post_types_does_not_resume(): void {
		update_option(
			'markdown_for_agents_cli_run',
			[
				'version' => MARKDOWN_FOR_AGENTS_VERSION,
				'started' => time(),
				'types'  => [ 'page' ],
				'since'  => 100,
				'done'   => [],
				'type'   => 'page',
				'cursor' => 40,
				'failed' => 0,
			]
		);
		$this->given_posts( 'post', [ 3 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post', 'page' ] )->generate( [], [ 'post-type' => 'post' ] );

		$this->assertSame( [ [ 'post', 0, 1 ], [ 'post', 3, 1 ] ], $this->id_query_args() );
	}

	/**
	 * @dataProvider stale_runs
	 */
	public function test_stale_run_does_not_resume( string $version, int $age ): void {
		update_option(
			'markdown_for_agents_cli_run',
			[
				'version' => $version,
				'started' => time() - $age,
				'types'   => [ 'post' ],
				'since'   => 100,
				'done'    => [],
				'type'    => 'post',
				'cursor'  => 40,
				'failed'  => 0,
			]
		);
		$this->given_posts( 'post', [ 3 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [] );

		$this->assertSame( [ [ 'post', 0, 1 ], [ 'post', 3, 1 ] ], $this->id_query_args() );
		$this->assertNull( $this->log_starting( 'Resuming an interrupted run' ) );
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function stale_runs(): array {
		return [
			'older plugin version' => [ '0.9.0', 60 ],
			'older than a day'     => [ MARKDOWN_FOR_AGENTS_VERSION, 25 * HOUR_IN_SECONDS ],
		];
	}

	public function test_sleep_pauses_between_posts(): void {
		$this->given_posts( 'post', [ 3, 7 ] );
		$this->generator->method( 'generate_post' )->willReturn( true );

		$this->commands( [ 'post' ] )->generate( [], [ 'sleep' => '0.25' ] );

		$this->assertSame( [ 250000, 250000 ], $GLOBALS['_mock_usleeps'] );
	}

	public function test_dry_run_records_no_run(): void {
		$this->commands( [ 'post' ] )->generate( [], [ 'dry-run' => true ] );

		$this->assertFalse( get_option( 'markdown_for_agents_cli_run' ) );
		$this->assertSame( [], $this->id_query_args() );
	}

	// -----------------------------------------------------------------------

	/** @param string[] $post_types */
	private function commands( array $post_types ): Commands {
		$options = array_merge( Options::get_defaults(), [ 'post_types' => $post_types ] );

		return new Commands( $options, $this->generator );
	}

	/**
	 * Register published posts and queue the one-ID-at-a-time cursor queries
	 * that walk them, ending with the empty result that finishes the type.
	 *
	 * @param int[] $ids
	 */
	private function given_posts( string $type, array $ids ): void {
		foreach ( $ids as $id ) {
			$post              = new \WP_Post();
			$post->ID          = $id;
			$post->post_type   = $type;
			$post->post_status = 'publish';
			$post->post_name   = $type . '-' . $id;
			$post->post_title  = ucfirst( $type ) . ' ' . $id;

			$GLOBALS['_mock_post_objects'][ $id ] = $post;
			$this->wpdb->mock_get_col_queue[]     = [ (string) $id ];
		}

		$this->wpdb->mock_get_col_queue[]          = [];
		$GLOBALS['_mock_post_counts'][ $type ] = [ 'publish' => count( $ids ) ];
	}

	/** Args of each prepared ID-cursor query: [ post_type, after_id, limit ]. */
	private function id_query_args(): array {
		$args = [];
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( (string) $query['query'], 'SELECT ID FROM' ) && [] !== $query['args'] ) {
				$args[] = $query['args'];
			}
		}
		return $args;
	}

	private function log_starting( string $prefix ): ?string {
		foreach ( get_mock_wp_cli_logs() as $line ) {
			if ( str_starts_with( $line, $prefix ) ) {
				return $line;
			}
		}
		return null;
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		rmdir( $dir );
	}
}

<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\CLI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Core\NeedsRegenTracker;
use Tclp\WpMarkdownForAgents\Generator\BundleGenerator;
use Tclp\WpMarkdownForAgents\Generator\ExportPolicy;
use Tclp\WpMarkdownForAgents\Generator\FileWriter;
use Tclp\WpMarkdownForAgents\Generator\Generator;
use Tclp\WpMarkdownForAgents\Generator\IndexGenerator;
use Tclp\WpMarkdownForAgents\Generator\ManifestGenerator;
use Tclp\WpMarkdownForAgents\Generator\OrphanPruner;
use Tclp\WpMarkdownForAgents\Generator\TaxonomyArchiveGenerator;
use Tclp\WpMarkdownForAgents\Jobs\PostTypeStage;
use Tclp\WpMarkdownForAgents\Stats\StatsRepository;

/**
 * WP-CLI commands for Markdown for Agents and Statistics.
 *
 * Register under the `markdown-agents` parent:
 *
 *   WP_CLI::add_command( 'markdown-agents', new Commands( $options, $generator ) );
 *
 * @since  1.0.0
 * @package Tclp\WpMarkdownForAgents\CLI
 */
class Commands {

	/**
	 * Option holding the state of a full `generate` run while it runs, so an
	 * interrupted run can be resumed. Deleted when the run finishes.
	 *
	 * @since 1.8.1
	 */
	public const RUN_OPTION = 'markdown_for_agents_cli_run';

	/**
	 * Posts between saves of a run's position. A resumed run repeats at most
	 * this many posts.
	 *
	 * @since 1.8.1
	 */
	private const SAVE_EVERY = 10;

	/**
	 * Oldest interrupted run that is resumed, in seconds. An older run starts
	 * again: posts it already wrote may have changed since, and a run that
	 * skipped them would still clear the "regenerate" notice.
	 *
	 * @since 1.8.1
	 */
	private const RESUME_MAX_AGE = 24 * HOUR_IN_SECONDS;

	/**
	 * Posts between flushes of the in-memory object cache. Measured on 1,800
	 * heavy posts: every 100 cost 9% more time, every 500 under 1% and still
	 * kept the peak 15% lower than never flushing.
	 *
	 * @since 1.8.1
	 */
	private const CACHE_FLUSH_EVERY = 500;

	/**
	 * Slowest posts named after each post type.
	 *
	 * @since 1.8.1
	 */
	private const SLOWEST_SHOWN = 5;

	/**
	 * @since  1.0.0
	 * @param  array<string, mixed>       $options           Plugin options.
	 * @param  Generator                  $generator         Generator instance.
	 * @param  FileWriter|null            $file_writer        FileWriter for manifest I/O.
	 * @param  TaxonomyArchiveGenerator|null $taxonomy_generator Optional taxonomy archive generator.
	 * @param  StatsRepository|null       $stats_repository  Optional stats repository for prune-stats.
	 * @param  IndexGenerator|null        $index_generator   Optional index generator for generate-indexes.
	 * @param  BundleGenerator|null       $bundle_generator  Optional bundle generator for the `bundle` subcommand.
	 */
	public function __construct(
		private readonly array $options,
		private readonly Generator $generator,
		private readonly ?FileWriter $file_writer = null,
		private readonly ?TaxonomyArchiveGenerator $taxonomy_generator = null,
		private readonly ?StatsRepository $stats_repository = null,
		private readonly ?IndexGenerator $index_generator = null,
		private readonly ?BundleGenerator $bundle_generator = null,
	) {}

	/**
	 * Generate Markdown export files.
	 *
	 * ## OPTIONS
	 *
	 * [--post-type=<type>]
	 * : Generate all posts of this type.
	 *
	 * [--post-id=<id>]
	 * : Generate a single post.
	 *
	 * [--dry-run]
	 * : Report what would be generated without writing files.
	 *
	 * [--force]
	 * : Start again from the first post, even if an earlier run of the same
	 *   command was interrupted. Without it, an interrupted run carries on
	 *   from where it stopped.
	 *
	 * [--sleep=<seconds>]
	 * : Pause after each post, to spread the load on a busy server. Decimals
	 *   are allowed, e.g. 0.5.
	 *
	 * [--with-manifest]
	 * : Generate manifest.json with content hashes and change tracking.
	 *
	 * [--incremental]
	 * : Only export changed documents (requires previous manifest.json).
	 *   Implies --with-manifest. Generates changes.json delta file.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents generate --post-type=post
	 *   wp markdown-agents generate --post-id=42
	 *   wp markdown-agents generate --incremental
	 *   wp markdown-agents generate --post-type=post --sleep=0.5
	 *
	 * Every published post is regenerated. Each post type ends with its average
	 * time per post and its slowest posts; add --debug to see every post's time.
	 *
	 * @since  1.0.0
	 * @param  array<int, string>    $args       Positional args.
	 * @param  array<string, string> $assoc_args Named args.
	 */
	public function generate( array $args, array $assoc_args ): void {
		$dry_run     = isset( $assoc_args['dry-run'] );
		$incremental = isset( $assoc_args['incremental'] );
		$post_id     = isset( $assoc_args['post-id'] ) ? (int) $assoc_args['post-id'] : null;
		$post_type   = $assoc_args['post-type'] ?? null;

		if ( null !== $post_id ) {
			$this->generate_single( $post_id, $dry_run );
			return;
		}

		$types = null !== $post_type
			? array( $post_type )
			: ExportPolicy::enabled_post_types( $this->options );

		$export_base = \Tclp\WpMarkdownForAgents\Core\Options::get_export_base( $this->options );

		if ( $incremental && $this->file_writer ) {
			$this->generate_incremental( $export_base, $types, $dry_run );
		} elseif ( $dry_run ) {
			foreach ( $types as $type ) {
				\WP_CLI::log( "[dry-run] Would generate all published posts of type: {$type}" );
			}
		} else {
			$pruner = new OrphanPruner( $this->options );
			$run    = $this->open_run( $types, isset( $assoc_args['force'] ), $pruner );
			$sleep  = max( 0.0, (float) ( $assoc_args['sleep'] ?? 0 ) );

			foreach ( $types as $type ) {
				if ( in_array( $type, $run['done'], true ) ) {
					continue;
				}

				$this->generate_type( (string) $type, $run, $sleep );
			}

			$this->prune_orphans( $pruner, $types, $run['since'], $run['failed'] );
			delete_option( self::RUN_OPTION );

			if ( isset( $assoc_args['with-manifest'] ) && $this->file_writer ) {
				$result = $this->generator->write_manifests( $export_base, $types );
				$result
					? \WP_CLI::success( 'manifest.json generated.' )
					: \WP_CLI::warning( 'manifest.json generation failed.' );
			}
		}

		if ( ! $dry_run ) {
			$this->rebuild_indexes();
			$this->rebuild_bundle();
		}
	}

	/**
	 * Build the OKF `.zip` bundle from the current export tree.
	 *
	 * ## OPTIONS
	 *
	 * [--if-stale]
	 * : Only rebuild when the bundle is missing or out of date; skip otherwise.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents bundle
	 *   wp markdown-agents bundle --if-stale
	 *
	 * @since  1.6.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function bundle( array $args, array $assoc_args ): void {
		if ( null === $this->bundle_generator ) {
			\WP_CLI::error( 'BundleGenerator is not available.' );
			return;
		}

		$result = $this->generator->rebuild_bundle( $this->bundle_generator, isset( $assoc_args['if-stale'] ) );

		if ( Generator::BUNDLE_DISABLED === $result['status'] ) {
			\WP_CLI::error( 'Bundle generation is disabled. Enable "bundle_enabled" in settings first.' );
			return;
		}

		if ( Generator::BUNDLE_FRESH === $result['status'] ) {
			\WP_CLI::log( 'Bundle is up to date; skipping.' );
			return;
		}

		if ( ! $result['manifests_ok'] ) {
			\WP_CLI::warning( 'One or more manifest.json files failed to write; bundle may be stale.' );
		}

		if ( Generator::BUNDLE_FAILED === $result['status'] ) {
			\WP_CLI::error( 'Bundle build failed.' );
			return;
		}

		$path = $this->bundle_generator->bundle_path();
		$size = file_exists( $path ) ? filesize( $path ) : false;

		\WP_CLI::success(
			false !== $size
				? sprintf( 'Bundle built: %s (%d bytes).', $path, $size )
				: sprintf( 'Bundle built: %s.', $path )
		);
	}

	/**
	 * Show generation status for each enabled post type.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents status
	 *
	 * @since  1.0.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function status( array $args, array $assoc_args ): void {
		$post_types  = ExportPolicy::enabled_post_types( $this->options );
		$export_base = \Tclp\WpMarkdownForAgents\Core\Options::get_export_base( $this->options );

		$rows = array();

		foreach ( $post_types as $type ) {
			$total = (int) wp_count_posts( $type )->publish; // phpcs:ignore WordPress.WP.PostsPerPage

			// Count .md files in the export directory, excluding index.md
			// (an OKF directory listing, not a generated post).
			$generated = $this->count_post_files( $export_base . '/' . $type );

			$rows[] = array(
				'post_type' => $type,
				'published' => $total,
				'generated' => $generated,
				'missing'   => max( 0, $total - $generated ),
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'post_type', 'published', 'generated', 'missing' ) );

		\WP_CLI::log( sprintf( 'Index files: %d', $this->count_index_files( $export_base ) ) );

		if ( ! empty( $this->options['bundle_enabled'] ) && null !== $this->bundle_generator ) {
			\WP_CLI::log( $this->bundle_status_line() );
		}
	}

	/**
	 * Delete Markdown export files.
	 *
	 * ## OPTIONS
	 *
	 * [--post-type=<type>]
	 * : Delete all .md files for this post type.
	 *
	 * [--post-id=<id>]
	 * : Delete the .md file for a single post.
	 *
	 * [--all]
	 * : Delete all generated files across all post types.
	 *
	 * [--yes]
	 * : Skip confirmation when using --all.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents delete --post-type=post
	 *   wp markdown-agents delete --all --yes
	 *
	 * @since  1.0.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function delete( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['all'] ) ) {
			\WP_CLI::confirm( 'Delete all generated Markdown files?', $assoc_args );

			$types = ExportPolicy::enabled_post_types( $this->options );
			foreach ( $types as $type ) {
				$this->delete_type( $type );
			}

			if ( $this->index_generator ) {
				$deleted = $this->index_generator->delete_all();
				\WP_CLI::log( sprintf( 'Index files deleted: %d', $deleted ) );
			}

			if ( null !== $this->bundle_generator ) {
				$bundle_removed = $this->bundle_generator->delete();
				\WP_CLI::log(
					$bundle_removed ? 'Bundle file deleted.' : 'No bundle file to delete.'
				);
			}

			\WP_CLI::success( 'All Markdown files deleted.' );
			return;
		}

		if ( isset( $assoc_args['post-id'] ) ) {
			$post_id = (int) $assoc_args['post-id'];
			$ok      = $this->generator->delete_post( $post_id );
			$ok
				? \WP_CLI::success( "Deleted file for post {$post_id}." )
				: \WP_CLI::error( "Could not delete file for post {$post_id}." );
			return;
		}

		if ( isset( $assoc_args['post-type'] ) ) {
			$this->delete_type( $assoc_args['post-type'] );
			\WP_CLI::success( 'Done.' );
			return;
		}

		\WP_CLI::error( 'Specify --post-type, --post-id, or --all.' );
	}

	/**
	 * Generate Markdown archive files for taxonomy terms.
	 *
	 * ## OPTIONS
	 *
	 * [--taxonomy=<slug>]
	 * : Generate only terms in this taxonomy. Omit to generate all public taxonomies.
	 *
	 * [--dry-run]
	 * : Report what would be generated without writing files.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents generate-taxonomies
	 *   wp markdown-agents generate-taxonomies --taxonomy=category
	 *   wp markdown-agents generate-taxonomies --dry-run
	 *
	 * @subcommand generate-taxonomies
	 * @alias generate_taxonomies
	 *
	 * @since  1.1.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function generate_taxonomies( array $args, array $assoc_args ): void {
		if ( null === $this->taxonomy_generator ) {
			\WP_CLI::error( 'TaxonomyArchiveGenerator is not available.' );
			return;
		}

		$taxonomy = $assoc_args['taxonomy'] ?? '';
		$dry_run  = isset( $assoc_args['dry-run'] );

		$taxonomies = $taxonomy
			? array( $taxonomy )
			: array_keys( get_taxonomies( array( 'public' => true ) ) );

		if ( $dry_run ) {
			foreach ( $taxonomies as $tax ) {
				\WP_CLI::log( "[dry-run] Would generate all terms in taxonomy: {$tax}" );
			}
			return;
		}

		$results = $this->taxonomy_generator->generate_all( $taxonomy );

		\WP_CLI::success(
			sprintf(
				'Taxonomy archives: %d generated, %d failed.',
				$results['success'],
				$results['failed']
			)
		);

		$this->rebuild_indexes();
		$this->rebuild_bundle();
	}

	/**
	 * Generate OKF `index.md` directory listings for posts and taxonomies.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be generated without writing files.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents generate-indexes
	 *   wp markdown-agents generate-indexes --dry-run
	 *
	 * @subcommand generate-indexes
	 * @alias generate_indexes
	 *
	 * @since  1.6.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function generate_indexes( array $args, array $assoc_args ): void {
		if ( null === $this->index_generator ) {
			\WP_CLI::error( 'IndexGenerator is not available.' );
			return;
		}

		$dry_run = isset( $assoc_args['dry-run'] );
		$results = $this->index_generator->generate_all( $dry_run );

		$verb = $dry_run ? 'Would write' : 'Written';
		\WP_CLI::success(
			sprintf( 'Indexes: %s %d, skipped %d.', $verb, $results['written'], $results['skipped'] )
		);
	}

	/**
	 * Prune access statistics older than a given number of days.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<n>]
	 * : Delete records older than this many days. Default: 90.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *   wp markdown-agents prune-stats
	 *   wp markdown-agents prune-stats --days=30 --yes
	 *
	 * @subcommand prune-stats
	 * @alias prune_stats
	 *
	 * @since  1.2.0
	 * @param  array<int, string>    $args
	 * @param  array<string, string> $assoc_args
	 */
	public function prune_stats( array $args, array $assoc_args ): void {
		if ( null === $this->stats_repository ) {
			\WP_CLI::error( 'StatsRepository is not available.' );
			return;
		}

		$days = max( 1, (int) ( $assoc_args['days'] ?? 90 ) );

		\WP_CLI::confirm(
			sprintf( 'Delete access stats older than %d days?', $days ),
			$assoc_args
		);

		try {
			$deleted = $this->stats_repository->delete_before_date( $days );
			\WP_CLI::success( sprintf( 'Deleted %d stat records older than %d days.', $deleted, $days ) );
		} catch ( \InvalidArgumentException $e ) {
			\WP_CLI::error( $e->getMessage() );
		}
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * @since  1.0.0
	 */
	private function generate_single( int $post_id, bool $dry_run ): void {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			\WP_CLI::error( "Post {$post_id} not found." );
			return;
		}

		$reason = ExportPolicy::ineligible_reason( $post, $this->options );
		if ( null !== $reason ) {
			\WP_CLI::warning( "Skipped: {$post->post_name} ({$reason})." );
			return;
		}

		if ( $dry_run ) {
			\WP_CLI::log( "[dry-run] Would generate: {$post->post_name} ({$post->post_type})" );
			return;
		}

		$ok = $this->generator->generate_post( $post );
		$ok
			? \WP_CLI::success( "Generated: {$post->post_name}" )
			: \WP_CLI::warning( "Failed: {$post->post_name}" );

		$this->rebuild_indexes();
		$this->rebuild_bundle();
	}

	/**
	 * Start a full run, or pick up the interrupted one for the same post types.
	 *
	 * A resumed run keeps the interrupted run's prune time, so the files that
	 * run already wrote count as current and are not pruned. A run is only
	 * resumed by the same plugin version and within RESUME_MAX_AGE: after an
	 * upgrade, files the run wrote may be in the old format.
	 *
	 * @since  1.8.1
	 * @param  string[]     $types  Post types this run generates.
	 * @param  bool         $force  Start again even if a matching run was interrupted.
	 * @param  OrphanPruner $pruner Pruner, for a new run's start time.
	 * @return array{version: string, started: int, types: string[], since: int|null, done: string[], type: string, cursor: int, failed: int}
	 */
	private function open_run( array $types, bool $force, OrphanPruner $pruner ): array {
		$types    = array_values( array_map( 'strval', $types ) );
		$previous = get_option( self::RUN_OPTION );

		if ( ! $force && $this->can_resume( $previous, $types ) ) {
			$run = array(
				'version' => MARKDOWN_FOR_AGENTS_VERSION,
				'started' => (int) $previous['started'],
				'types'   => $types,
				'since'   => isset( $previous['since'] ) ? (int) $previous['since'] : null,
				'done'    => array_values( array_map( 'strval', (array) ( $previous['done'] ?? array() ) ) ),
				'type'    => (string) ( $previous['type'] ?? '' ),
				'cursor'  => (int) ( $previous['cursor'] ?? 0 ),
				'failed'  => (int) ( $previous['failed'] ?? 0 ),
			);

			\WP_CLI::log( 'Resuming an interrupted run. Use --force to start again from the first post.' );

			return $run;
		}

		$run = array(
			'version' => MARKDOWN_FOR_AGENTS_VERSION,
			'started' => time(),
			'types'   => $types,
			'since'   => $pruner->mark(),
			'done'    => array(),
			'type'    => '',
			'cursor'  => 0,
			'failed'  => 0,
		);

		update_option( self::RUN_OPTION, $run, false );

		return $run;
	}

	/**
	 * Whether a saved run can be resumed: same post types, same plugin
	 * version, and started within RESUME_MAX_AGE.
	 *
	 * @since  1.8.1
	 * @param  mixed    $previous Saved run state, or false when there is none.
	 * @param  string[] $types    Post types this run generates.
	 */
	private function can_resume( mixed $previous, array $types ): bool {
		return is_array( $previous )
			&& ( $previous['types'] ?? null ) === $types
			&& ( $previous['version'] ?? null ) === MARKDOWN_FOR_AGENTS_VERSION
			&& isset( $previous['started'] )
			&& time() - (int) $previous['started'] <= self::RESUME_MAX_AGE;
	}

	/**
	 * Generate every published post of one type, one post at a time.
	 *
	 * Walks posts with the bulk job's PostTypeStage, so one post that throws is
	 * reported and skipped rather than ending the run. The position is saved
	 * every SAVE_EVERY posts, so a run that is stopped can be resumed.
	 *
	 * @since  1.0.0
	 * @since  1.8.1 Walks by ID cursor, resumes, times each post and can pause.
	 * @param  string                                                                                $post_type Post type slug.
	 * @param  array{version: string, started: int, types: string[], since: int|null, done: string[], type: string, cursor: int, failed: int} $run Run state, updated in place.
	 * @param  float                                                                                 $sleep     Seconds to pause after each post.
	 */
	private function generate_type( string $post_type, array &$run, float $sleep ): void {
		global $wpdb;

		$stage   = new PostTypeStage( $wpdb, $this->generator, $this->options, $post_type );
		$cursor  = $post_type === $run['type'] ? $run['cursor'] : 0;
		$label   = $cursor > 0 ? "Generating {$post_type} (resumed)" : "Generating {$post_type}";
		$counts  = array(
			'processed' => 0,
			'skipped'   => 0,
			'failed'    => 0,
		);
		$timings = array();

		$run['type']   = $post_type;
		$run['cursor'] = $cursor;

		$progress = \WP_CLI\Utils\make_progress_bar( $label, $stage->count_remaining( $cursor ) );

		while ( true ) {
			$started = microtime( true );
			$batch   = $stage->process_batch( $cursor, 1 );

			if ( $batch['next_cursor'] === $cursor ) {
				break;
			}

			$seconds  = microtime( true ) - $started;
			$cursor   = (int) $batch['next_cursor'];
			$failures = count( $batch['errors'] );

			$counts['processed'] += (int) $batch['processed'];
			$counts['skipped']   += (int) $batch['skipped'];
			$counts['failed']    += $failures;
			$run['failed']       += $failures;
			$run['cursor']        = $cursor;
			$timings[ $cursor ]   = $seconds;

			foreach ( $batch['errors'] as $error ) {
				\WP_CLI::warning( sprintf( '%s %d: %s', $post_type, $error['post_id'] ?? $cursor, $error['message'] ) );
			}

			\WP_CLI::debug( sprintf( '%s %d: %.3fs', $post_type, $cursor, $seconds ), 'markdown-agents' );
			$progress->tick();

			if ( 0 === count( $timings ) % self::SAVE_EVERY ) {
				update_option( self::RUN_OPTION, $run, false );
			}

			if ( 0 === count( $timings ) % self::CACHE_FLUSH_EVERY ) {
				$this->flush_runtime_cache();
			}

			if ( $sleep > 0 ) {
				usleep( (int) round( $sleep * 1000000 ) );
			}
		}

		$progress->finish();

		$run['done'][] = $post_type;
		$run['type']   = '';
		$run['cursor'] = 0;
		update_option( self::RUN_OPTION, $run, false );

		( new NeedsRegenTracker() )->clear( $post_type );

		\WP_CLI::success(
			sprintf(
				'%s: %d generated, %d skipped, %d failed.',
				$post_type,
				$counts['processed'],
				$counts['skipped'],
				$counts['failed']
			)
		);

		if ( $timings ) {
			\WP_CLI::log( $this->timing_line( $post_type, $timings ) );
		}
	}

	/**
	 * One line naming the average time per post and the slowest posts, so a
	 * slow run says where its time went.
	 *
	 * @since  1.8.1
	 * @param  string             $post_type Post type slug.
	 * @param  array<int, float> $timings    Seconds per post, keyed by post ID.
	 */
	private function timing_line( string $post_type, array $timings ): string {
		$average = array_sum( $timings ) / count( $timings );

		arsort( $timings );

		$slowest = array();
		foreach ( array_slice( $timings, 0, self::SLOWEST_SHOWN, true ) as $post_id => $seconds ) {
			$slowest[] = sprintf( '%d (%.2fs)', $post_id, $seconds );
		}

		return sprintf( '%s: %.2fs per post on average. Slowest: %s.', $post_type, $average, implode( ', ', $slowest ) );
	}

	/**
	 * Empty WordPress's in-memory object cache. Posts, terms and meta that
	 * other posts' blocks and links load stay cached for the whole process,
	 * so a long run otherwise grows by tens of kilobytes per post. Skipped
	 * when an object cache drop-in can't flush only its in-memory copy.
	 *
	 * @since  1.8.1
	 */
	private function flush_runtime_cache(): void {
		if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Delete Markdown files a full generation run did not rewrite.
	 *
	 * Skipped when any post failed: its previous file must stay.
	 *
	 * @since  1.7.3
	 * @param  OrphanPruner $pruner Pruner.
	 * @param  string[]     $types  Post types the run generated.
	 * @param  int|null     $since  Time from OrphanPruner::mark(), or null to skip.
	 * @param  int          $failed Posts that failed to generate.
	 */
	private function prune_orphans( OrphanPruner $pruner, array $types, ?int $since, int $failed ): void {
		if ( null === $since ) {
			return;
		}

		if ( $failed > 0 ) {
			\WP_CLI::warning( 'Old Markdown files were kept because some posts failed to generate.' );
			return;
		}

		$pruned = 0;
		foreach ( $types as $type ) {
			$pruned += $pruner->prune( (string) $type, $since );
		}

		if ( $pruned > 0 ) {
			\WP_CLI::log( sprintf( 'Removed %d old Markdown files that no longer match a post.', $pruned ) );
		}
	}

	/**
	 * Run an incremental export for the given post types.
	 *
	 * Loads the previous manifest, skips unchanged documents, and generates
	 * manifest.json + changes.json for each post type.
	 *
	 * @since  1.1.0
	 * @param  string   $export_base Absolute path to the export base directory.
	 * @param  string[] $post_types  Post type slugs to include.
	 * @param  bool     $dry_run     If true, report without writing files.
	 */
	private function generate_incremental( string $export_base, array $post_types, bool $dry_run ): void {
		$batch_size = 100;

		foreach ( $post_types as $post_type ) {
			$type_dir = trailingslashit( $export_base ) . $post_type . '/';
			$manifest = new ManifestGenerator( $type_dir, $this->file_writer );
			$type_ids = array();
			$offset   = 0;
			$exported = 0;
			$skipped  = 0;
			$failed   = 0;

			do {
				$posts = get_posts(
					array(
						'post_type'      => $post_type,
						'post_status'    => 'publish',
						'posts_per_page' => $batch_size, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
						'offset'         => $offset,
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'no_found_rows'  => true,
					)
				);

				$fetched = count( $posts );

				foreach ( $posts as $post ) {
					$relative_path = ExportPolicy::post_type_relative_path( $post );
					$type_ids[]    = $post->ID;

					if ( $manifest->is_changed( $post ) ) {
						if ( $dry_run ) {
							\WP_CLI::log( "[dry-run] Would export: {$post->post_name}" );
						} elseif ( $this->generator->generate_post( $post ) ) {
							++$exported;
						} else {
							++$failed;
						}
					} else {
						++$skipped;
					}

					// Add all documents to the manifest (changed or not).
					$full_path = $this->generator->get_export_path( $post );
					if ( file_exists( $full_path ) ) {
						$manifest->add_document( $post, $relative_path );
					}

					clean_post_cache( $post );
				}

				$offset += $batch_size;
			} while ( $fetched === $batch_size );

			$manifest->mark_deleted_documents( $type_ids );

			if ( $dry_run ) {
				\WP_CLI::log(
					sprintf( '[dry-run] %s: %d changed, %d unchanged.', $post_type, $exported + $failed, $skipped )
				);
				continue;
			}

			$manifest->save();
			$manifest->save_changes_file();

			\WP_CLI::success(
				sprintf(
					'%s: %d exported, %d unchanged, %d failed.',
					$post_type,
					$exported,
					$skipped,
					$failed
				)
			);
		}
	}

	/**
	 * Count the .md files under a post type's directory, including child pages
	 * in subdirectories, excluding the type's own index.md (an OKF directory
	 * listing, not a generated post).
	 *
	 * @since  1.6.0
	 * @since  1.8.1 Counts child pages in subdirectories.
	 * @param  string $dir Absolute directory path.
	 * @return int
	 */
	private function count_post_files( string $dir ): int {
		if ( ! is_dir( $dir ) ) {
			return 0;
		}

		$index = rtrim( $dir, '/\\' ) . DIRECTORY_SEPARATOR . 'index.md';
		$count = 0;
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $files as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isFile() && 'md' === $file->getExtension() && $file->getPathname() !== $index ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Regenerate every index.md after a bulk generate run and print the counts.
	 * No-op when the index generator was not wired up.
	 *
	 * @since  1.6.0
	 */
	private function rebuild_indexes(): void {
		if ( null === $this->index_generator ) {
			return;
		}

		$results = $this->index_generator->generate_all();

		\WP_CLI::log( sprintf( 'Indexes: %d written, %d skipped.', $results['written'], $results['skipped'] ) );
	}

	/**
	 * Rebuild the OKF `.zip` bundle after a bulk generate run, when enabled.
	 * No-op unless the bundle generator was wired up and `bundle_enabled` is on.
	 *
	 * @since  1.6.0
	 */
	private function rebuild_bundle(): void {
		if ( null === $this->bundle_generator ) {
			return;
		}

		$result = $this->generator->rebuild_bundle( $this->bundle_generator );

		if ( Generator::BUNDLE_DISABLED === $result['status'] ) {
			return;
		}

		if ( ! $result['manifests_ok'] ) {
			\WP_CLI::warning( 'One or more manifest.json files failed to write; bundle may be stale.' );
		}

		if ( Generator::BUNDLE_BUILT === $result['status'] ) {
			\WP_CLI::log( sprintf( 'Bundle rebuilt: %s', $this->bundle_generator->bundle_path() ) );
		} else {
			\WP_CLI::warning( 'Bundle rebuild failed.' );
		}
	}

	/**
	 * Compose the bundle freshness line for `status`, disambiguating the
	 * mid-debounce window: a save deletes the tree hash immediately, so
	 * "stale" alone doesn't say whether a rebuild is already scheduled.
	 *
	 * @since  1.6.0
	 */
	private function bundle_status_line(): string {
		$path = $this->bundle_generator->bundle_path();

		if ( ! file_exists( $path ) ) {
			return 'Bundle: missing';
		}

		if ( ! $this->bundle_generator->is_stale() ) {
			return sprintf( 'Bundle: fresh (%s)', $path );
		}

		return wp_next_scheduled( 'markdown_for_agents_rebuild_bundle' )
			? sprintf( 'Bundle: stale — rebuild scheduled (%s)', $path )
			: sprintf( 'Bundle: stale — no rebuild scheduled (%s)', $path );
	}

	/**
	 * Count every index.md file under the export base: the bundle root, each
	 * post type directory, the taxonomy root, and each taxonomy directory.
	 *
	 * @since  1.6.0
	 * @param  string $export_base Absolute path to the export base directory.
	 * @return int
	 */
	private function count_index_files( string $export_base ): int {
		$count = 0;

		if ( file_exists( $export_base . '/index.md' ) ) {
			++$count;
		}

		foreach ( ExportPolicy::enabled_post_types( $this->options ) as $type ) {
			if ( file_exists( $export_base . '/' . $type . '/index.md' ) ) {
				++$count;
			}
		}

		if ( file_exists( $export_base . '/' . ExportPolicy::TAXONOMY_DIR . '/index.md' ) ) {
			++$count;
		}

		foreach ( array_keys( get_taxonomies( array( 'public' => true ) ) ) as $taxonomy ) {
			if ( file_exists( $export_base . '/' . ExportPolicy::TAXONOMY_DIR . '/' . $taxonomy . '/index.md' ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Delete every .md file under a post type's directory, including child
	 * pages nested in subdirectories, then remove subdirectories left empty.
	 *
	 * @since  1.0.0
	 * @since  1.7.3 Recurses into subdirectories.
	 */
	private function delete_type( string $post_type ): void {
		// Post type names are keys, so anything else (e.g. `..`) would point
		// the recursive delete outside the type's own directory.
		if ( '' === $post_type || sanitize_key( $post_type ) !== $post_type ) {
			\WP_CLI::error( "Invalid post type: {$post_type}" );
			return;
		}

		$export_base = \Tclp\WpMarkdownForAgents\Core\Options::get_export_base( $this->options );
		$type_dir    = $export_base . '/' . $post_type;

		if ( ! is_dir( $type_dir ) ) {
			\WP_CLI::log( "No export directory for {$post_type}." );
			return;
		}

		$real_base = realpath( $type_dir );
		$deleted   = 0;
		$iterator  = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $type_dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $file ) {
			/** @var \SplFileInfo $file */
			$real_file = $file->getRealPath();
			if ( false === $real_base || false === $real_file || ! str_starts_with( $real_file, $real_base . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			if ( $file->isDir() ) {
				// Children come first, so a subdirectory emptied above can go too.
				if ( ! ( new \FilesystemIterator( $real_file ) )->valid() ) {
					rmdir( $real_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			} elseif ( 'md' === $file->getExtension() && unlink( $real_file ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				++$deleted;
			}
		}

		\WP_CLI::log( sprintf( 'Deleted %d files for %s.', $deleted, $post_type ) );
	}
}

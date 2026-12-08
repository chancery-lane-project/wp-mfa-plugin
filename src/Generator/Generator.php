<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Generator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Core\Options;

/**
 * Orchestrates Markdown file generation for WordPress posts, and manifest
 * bookkeeping for the export tree.
 *
 * Coordinates FrontmatterBuilder, ContentFilter, Converter, YamlFormatter,
 * and FileWriter. All collaborators are injected via the constructor for
 * full testability.
 *
 * @since  1.0.0
 * @package Tclp\WpMarkdownForAgents\Generator
 */
class Generator {

	public const BUNDLE_DISABLED = 'disabled';
	public const BUNDLE_FRESH    = 'fresh';
	public const BUNDLE_BUILT    = 'built';
	public const BUNDLE_FAILED   = 'failed';

	/**
	 * Content fields entry that stands for the post body itself.
	 *
	 * @since 1.8.1
	 */
	public const POST_CONTENT_FIELD = 'post_content';

	/**
	 * @since  1.0.0
	 * @param  array<string, mixed>           $options              Plugin options.
	 * @param  FrontmatterBuilder             $frontmatter_builder  Builds the frontmatter array.
	 * @param  ContentFilter                  $content_filter       Cleans HTML before conversion.
	 * @param  Converter                      $converter            Converts HTML to Markdown.
	 * @param  YamlFormatter                  $yaml_formatter       Serialises frontmatter to YAML.
	 * @param  FileWriter                     $file_writer          Handles filesystem I/O.
	 * @param  FieldResolver                  $field_resolver       Resolves custom field values.
	 * @param  TaxonomyArchiveGenerator|null  $taxonomy_generator   Optional taxonomy archive generator.
	 * @param  LinkRewriter|null              $link_rewriter        Optional; when present, internal links are rewritten to .md URLs.
	 */
	public function __construct(
		private readonly array $options,
		private readonly FrontmatterBuilder $frontmatter_builder,
		private readonly ContentFilter $content_filter,
		private readonly Converter $converter,
		private readonly YamlFormatter $yaml_formatter,
		private readonly FileWriter $file_writer,
		private readonly FieldResolver $field_resolver,
		private readonly ?TaxonomyArchiveGenerator $taxonomy_generator = null,
		private readonly ?LinkRewriter $link_rewriter = null,
	) {}

	/**
	 * Generate a Markdown export file for a single post.
	 *
	 * @since  1.0.0
	 * @param  \WP_Post $post The post to generate for.
	 * @return bool True on success, false on failure or skip.
	 */
	public function generate_post( \WP_Post $post ): bool {
		$content = $this->get_post_markdown( $post );

		if ( null === $content ) {
			return false;
		}

		$path   = $this->get_export_path( $post );
		$result = $this->file_writer->write( $path, $content );

		if ( $result ) {
			/**
			 * Fired after a Markdown export file is successfully written.
			 *
			 * @since  1.0.0
			 * @param  string    $path The filesystem path to the written file.
			 * @param  \WP_Post  $post The post.
			 */
			do_action( 'markdown_for_agents_file_generated', $path, $post );
		}

		return $result;
	}

	/**
	 * Build the Markdown content for a post without writing to disk.
	 *
	 * Returns null if the post is not eligible for export (wrong type or status).
	 *
	 * @since  1.2.0
	 * @param  \WP_Post $post The post.
	 * @return string|null Rendered Markdown (YAML frontmatter + body), or null.
	 */
	public function get_post_markdown( \WP_Post $post ): ?string {
		if ( ! $this->is_eligible( $post ) ) {
			return null;
		}

		$frontmatter = $this->frontmatter_builder->build( $post );
		$html        = $this->render_as_permalink_request(
			$post,
			fn(): string => $this->with_post_context(
				$post,
				fn(): string => $this->without_autoembed( $post, fn(): string => $this->get_post_content( $post ) )
			)
		);
		$html        = $this->content_filter->filter( $html );
		$markdown    = $this->converter->convert( $html, $post );

		// The title also leads the body, so a reader that drops the frontmatter still gets it.
		$title = is_string( $frontmatter['title'] ?? null )
			? trim( (string) preg_replace( '/\s+/u', ' ', $frontmatter['title'] ) )
			: '';
		if ( '' !== $title ) {
			$markdown = '' === $markdown ? '# ' . $title : '# ' . $title . "\n\n" . $markdown;
		}

		if ( ! empty( $this->options['include_taxonomy_topics'] ) ) {
			$topics = $this->build_topics_section( $post );
			if ( '' !== $topics ) {
				$markdown .= "\n\n" . $topics;
			}
		}

		if ( null !== $this->link_rewriter ) {
			$markdown = $this->link_rewriter->rewrite( $markdown );
		}

		$yaml = $this->yaml_formatter->format( $frontmatter );
		return $yaml . "\n" . $markdown;
	}

	/**
	 * Generate Markdown files for all published posts of a given post type.
	 *
	 * Processes in batches of 100 to avoid memory exhaustion on large sites.
	 * Never uses posts_per_page: -1.
	 *
	 * @since  1.0.0
	 * @param  string        $post_type The post type slug.
	 * @param  callable|null $progress  Optional callback( int $done ) called after each post.
	 * @return array{success: int, failed: int, skipped: int}
	 */
	public function generate_post_type( string $post_type, ?callable $progress = null ): array {
		$results    = array(
			'success' => 0,
			'failed'  => 0,
			'skipped' => 0,
		);
		$batch_size = 100;
		$offset     = 0;

		do {
			$posts = get_posts(
				array( // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => $batch_size,
				'offset'         => $offset,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				)
			);

			foreach ( $posts as $post ) {
				if ( ! $this->is_eligible( $post ) ) {
					++$results['skipped'];
				} elseif ( $this->generate_post( $post ) ) {
					++$results['success'];
				} else {
					++$results['failed'];
				}

				if ( is_callable( $progress ) ) {
					$progress( $results['success'] + $results['failed'] + $results['skipped'] );
				}

				// Evict this post's caches so long runs over many posts don't
				// inflate the object cache. Only clears entries for this post.
				clean_post_cache( $post );
			}

			$offset += $batch_size;
		} while ( count( $posts ) === $batch_size );

		return $results;
	}

	/**
	 * Delete the Markdown export file for a post.
	 *
	 * @since  1.0.0
	 * @param  int $post_id The post ID.
	 * @return bool True on success or file not found, false on failure.
	 */
	public function delete_post( int $post_id ): bool {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		$path   = $this->get_export_path( $post );
		$result = $this->file_writer->delete( $path );

		if ( $result ) {
			/**
			 * Fired after a Markdown export file is deleted.
			 *
			 * @since  1.0.0
			 * @param  string $path    The filesystem path of the deleted file.
			 * @param  int    $post_id The post ID.
			 */
			do_action( 'markdown_for_agents_file_deleted', $path, $post_id );
		}

		return $result;
	}

	/**
	 * Return the full filesystem path for a post's Markdown export file.
	 *
	 * Path pattern: {export_dir}/{post-type}/{post-slug}.md, with ancestor slugs
	 * as directories for hierarchical types (see ExportPolicy::post_relative_path()).
	 *
	 * @since  1.0.0
	 * @param  \WP_Post|int $post The post object or ID.
	 * @return string
	 */
	public function get_export_path( \WP_Post|int $post ): string {
		if ( is_int( $post ) ) {
			$post = get_post( $post );
		}

		$base = \Tclp\WpMarkdownForAgents\Core\Options::get_export_base( $this->options );
		$path = $base . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, ExportPolicy::post_relative_path( $post ) );

		/**
		 * Override the export file path for a given post.
		 *
		 * @since  1.0.0
		 * @param  string    $path The default export path.
		 * @param  \WP_Post  $post The post.
		 */
		$filtered = (string) apply_filters( 'markdown_for_agents_export_path', $path, $post );

		if ( $filtered === $path ) {
			return $path;
		}

		// Reject any filtered path that escapes the export base directory. The
		// check tolerates directories that do not exist yet, which FileWriter
		// creates on write.
		return $this->file_writer->is_safe_path( $filtered ) ? $filtered : $path;
	}

	/**
	 * Rebuild the OKF bundle, refreshing manifests first.
	 *
	 * Single coordinator for every rebuild path (CLI, admin AJAX, cron), so
	 * the "manifests before bundle" ordering is structural rather than a
	 * convention each caller repeats. Callers translate the returned status
	 * into their own channel's reporting (WP_CLI, error_log, or silence).
	 *
	 * A failed manifest write does not abort the build: a stale-but-present
	 * manifest inside a fresh bundle is preferable to no bundle at all.
	 *
	 * @since  1.6.0
	 * @param  BundleGenerator $bundle_generator The bundle builder.
	 * @param  bool            $only_if_stale    Skip when the bundle is already fresh.
	 * @return array{status: string, manifests_ok: bool} status is one of the
	 *         BUNDLE_* constants; manifests_ok is false when one or more
	 *         manifest.json writes failed.
	 */
	public function rebuild_bundle( BundleGenerator $bundle_generator, bool $only_if_stale = false ): array {
		if ( empty( $this->options['bundle_enabled'] ) ) {
			return array(
				'status'       => self::BUNDLE_DISABLED,
				'manifests_ok' => true,
			);
		}

		if ( $only_if_stale && ! $bundle_generator->is_stale() ) {
			return array(
				'status'       => self::BUNDLE_FRESH,
				'manifests_ok' => true,
			);
		}

		$manifests_ok = $this->write_manifests(
			Options::get_export_base( $this->options ),
			ExportPolicy::enabled_post_types( $this->options )
		);

		return array(
			'status'       => $bundle_generator->build() ? self::BUNDLE_BUILT : self::BUNDLE_FAILED,
			'manifests_ok' => $manifests_ok,
		);
	}

	/**
	 * Build and save a manifest.json per post-type folder.
	 *
	 * Each post type gets its own manifest inside its export subdirectory,
	 * enabling independent change tracking per content type.
	 *
	 * @since  1.6.0
	 * @param  string   $export_base Absolute path to the export base directory.
	 * @param  string[] $post_types  Post type slugs to include.
	 * @return bool True if all manifests saved successfully.
	 */
	public function write_manifests( string $export_base, array $post_types ): bool {
		$success    = true;
		$batch_size = 100;

		foreach ( $post_types as $post_type ) {
			$type_dir = trailingslashit( $export_base ) . $post_type . '/';
			$manifest = new ManifestGenerator( $type_dir, $this->file_writer );
			$type_ids = array();
			$offset   = 0;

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
					$full_path     = $this->get_export_path( $post );
					$relative_path = ExportPolicy::post_type_relative_path( $post );
					$type_ids[]    = $post->ID;

					if ( file_exists( $full_path ) ) {
						$manifest->add_document( $post, $relative_path );
					}

					clean_post_cache( $post );
				}

				$offset += $batch_size;
			} while ( $fetched === $batch_size );

			$manifest->mark_deleted_documents( $type_ids );

			if ( ! $manifest->save() ) {
				$success = false;
			}
		}

		return $success;
	}

	/**
	 * Hook callback for save_post — deletes the export file when a published post
	 * gains a password or is marked excluded via meta, regardless of auto_generate.
	 *
	 * Status-change deletions are handled by on_transition_post_status. This covers
	 * the cases where post_status stays 'publish' but the file should be removed.
	 * When auto_generate is off, existing term archives are refreshed too, so
	 * they stop listing the post.
	 *
	 * @since  1.2.0
	 * @since  1.8.0 Refreshes existing term archives when auto_generate is off.
	 * @param  int      $post_id The post ID.
	 * @param  \WP_Post $post    The post object.
	 */
	public function on_save_post_cleanup( int $post_id, \WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		$excluded = (bool) get_post_meta( $post->ID, '_markdown_for_agents_excluded', true );

		if ( ( 'publish' === $post->post_status && '' !== $post->post_password ) || $excluded ) {
			try {
				$this->delete_post( $post_id );
				$this->refresh_existing_term_archives( $post_id );
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
					error_log( 'WP Markdown for Agents: on_save_post_cleanup failed for post ' . $post_id . ': ' . $e->getMessage() );
				}
			}
		}
	}

	/**
	 * Hook callback for before_delete_post — deletes the export file before the
	 * post is permanently removed from the database.
	 *
	 * Registered unconditionally so files are cleaned up on hard-delete even when
	 * auto_generate is disabled or the post bypassed the trash.
	 *
	 * @since  1.2.0
	 * @param  int $post_id The post ID about to be deleted.
	 */
	public function on_before_delete_post( int $post_id ): void {
		try {
			$this->delete_post( $post_id );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
				error_log( 'WP Markdown for Agents: on_before_delete_post failed for post ' . $post_id . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Hook callback for transition_post_status — deletes the export file when
	 * a post moves to any status other than 'publish'.
	 *
	 * Registered unconditionally so files are cleaned up even when auto_generate
	 * is disabled (e.g. files created via CLI or manual regeneration). Every
	 * non-public status counts, including 'future' and custom statuses added
	 * by other plugins. Objects being created ('new' -> anything, such as each
	 * revision WordPress inserts) have no export file and are skipped.
	 *
	 * @since  1.2.0
	 * @since  1.8.0 Covers every non-public status; refreshes existing term
	 *               archives when auto_generate is off.
	 * @param  string   $new_status New post status.
	 * @param  string   $old_status Previous post status.
	 * @param  \WP_Post $post       The post object.
	 */
	public function on_transition_post_status( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( $new_status === $old_status || 'publish' === $new_status || 'new' === $old_status ) {
			return;
		}

		try {
			if ( 'trash' === $new_status ) {
				// WordPress renames the slug to `{slug}__trashed(-N)?` inside wp_insert_post
				// before this hook fires, so get_post() would return the wrong slug.
				// Clone the post object and restore the original slug for path resolution.
				$lookup            = clone $post;
				$lookup->post_name = (string) preg_replace( '/__trashed(-\d+)?$/', '', $post->post_name );
				$path              = $this->get_export_path( $lookup );
				if ( $this->file_writer->delete( $path ) ) {
					do_action( 'markdown_for_agents_file_deleted', $path, $post->ID );
				}
			} else {
				$this->delete_post( $post->ID );
			}

			$this->refresh_existing_term_archives( $post->ID );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
				error_log( 'WP Markdown for Agents: on_transition_post_status failed for post ' . $post->ID . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Hook callback for post_updated — moves export files when a post's slug
	 * or parent changes.
	 *
	 * Deletes the post's file at its old path; on_save_post, which runs next,
	 * writes the new one. Child pages' paths include their ancestors' slugs,
	 * so for hierarchical types each published descendant is regenerated at
	 * its new path and its old file removed. Trashing and restoring rename the
	 * slug too, but those are left to on_transition_post_status.
	 *
	 * @since  1.7.3
	 * @param  int      $post_id     The post ID.
	 * @param  \WP_Post $post_after  The post as saved.
	 * @param  \WP_Post $post_before The post before the update.
	 */
	public function on_post_updated( int $post_id, \WP_Post $post_after, \WP_Post $post_before ): void {
		if ( $post_after->post_name === $post_before->post_name && $post_after->post_parent === $post_before->post_parent ) {
			return;
		}

		if ( 'trash' === $post_after->post_status || 'trash' === $post_before->post_status ) {
			return;
		}

		try {
			$old_path = $this->get_export_path( $post_before );
			$new_path = $this->get_export_path( $post_after );

			if ( $old_path === $new_path ) {
				return;
			}

			$this->delete_file_if_exists( $old_path, $post_id );

			if ( ! is_post_type_hierarchical( $post_after->post_type ) ) {
				return;
			}

			// A descendant's path starts with its ancestor's path minus `.md`.
			$old_dir     = substr( $old_path, 0, -3 );
			$new_dir     = substr( $new_path, 0, -3 );
			$descendants = get_pages(
				array(
					'child_of'  => $post_id,
					'post_type' => $post_after->post_type,
				)
			);

			foreach ( is_array( $descendants ) ? $descendants : array() as $descendant ) {
				$path = $this->get_export_path( $descendant );

				if ( str_starts_with( $path, $new_dir . DIRECTORY_SEPARATOR ) ) {
					$this->delete_file_if_exists( $old_dir . substr( $path, strlen( $new_dir ) ), $descendant->ID );
				}

				$this->generate_post( $descendant );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
				error_log( 'WP Markdown for Agents: on_post_updated failed for post ' . $post_id . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Delete an export file left at a superseded path, if there is one.
	 *
	 * @since  1.7.3
	 * @param  string $path    Absolute path to the old file.
	 * @param  int    $post_id The post the file belonged to.
	 */
	private function delete_file_if_exists( string $path, int $post_id ): void {
		if ( file_exists( $path ) && $this->file_writer->delete( $path ) ) {
			do_action( 'markdown_for_agents_file_deleted', $path, $post_id );
		}
	}

	/**
	 * Hook callback for save_post — generates or deletes the export file.
	 *
	 * Skips autosaves, revisions, and uses a post meta flag to prevent
	 * recursive triggers.
	 *
	 * @since  1.0.0
	 * @param  int      $post_id The post ID.
	 * @param  \WP_Post $post    The post object.
	 */
	public function on_save_post( int $post_id, \WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Guard against recursive triggers from within generate_post.
		if ( get_post_meta( $post_id, '_markdown_for_agents_generating', true ) ) {
			return;
		}

		try {
			update_post_meta( $post_id, '_markdown_for_agents_generating', '1' );

			$excluded = (bool) get_post_meta( $post->ID, '_markdown_for_agents_excluded', true );

			if ( 'publish' === $post->post_status && '' === $post->post_password && ! $excluded ) {
				$this->generate_post( $post );
			} else {
				$this->delete_post( $post_id );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
				error_log( 'WP Markdown for Agents: on_save_post failed for post ' . $post_id . ': ' . $e->getMessage() );
			}
		} finally {
			delete_post_meta( $post_id, '_markdown_for_agents_generating' );
		}

		// Regenerate taxonomy archives for all terms on this post (outside guard block).
		try {
			if ( ! empty( $this->options['auto_generate'] ) && null !== $this->taxonomy_generator ) {
				$this->regenerate_term_archives( $post_id );
			}
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-only, guarded by WP_DEBUG.
				error_log( 'WP Markdown for Agents: term archive regeneration failed for post ' . $post_id . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Cache the taxonomy terms for a post before it is deleted.
	 *
	 * Call this from a before_delete_post hook, then call
	 * regenerate_term_archives_after_delete() from after_delete_post.
	 *
	 * @since  1.1.0
	 * @param  int $post_id The post ID about to be deleted.
	 */
	public function cache_post_terms( int $post_id ): void {
		if ( empty( $this->options['auto_generate'] ) || null === $this->taxonomy_generator ) {
			return;
		}

		$taxonomies = array_keys( get_taxonomies( array( 'public' => true ) ) );
		$cached     = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = wp_get_post_terms( $post_id, $taxonomy );

			if ( is_array( $terms ) && ! is_wp_error( $terms ) ) {
				$cached = array_merge( $cached, $terms );
			}
		}

		$this->pending_deletion_terms[ $post_id ] = $cached;
	}

	/**
	 * Regenerate term archives for a post that has just been deleted.
	 *
	 * Must be preceded by a call to cache_post_terms() for the same post ID.
	 *
	 * @since  1.1.0
	 * @param  int      $post_id The post ID that was deleted.
	 * @param  \WP_Post $post    The post object (already deleted from DB).
	 */
	public function regenerate_term_archives_after_delete( int $post_id, \WP_Post $post ): void {
		if ( empty( $this->options['auto_generate'] ) || null === $this->taxonomy_generator ) {
			return;
		}

		$terms = $this->pending_deletion_terms[ $post_id ] ?? array();
		unset( $this->pending_deletion_terms[ $post_id ] );

		foreach ( $terms as $term ) {
			$this->taxonomy_generator->generate_term( $term );
		}
	}

	/** @var array<int, \WP_Term[]> */
	private array $pending_deletion_terms = array();

	/**
	 * Get the HTML content for a post.
	 *
	 * When content fields are configured for the post type, those fields are
	 * used as the body content, in the order listed. post_content is left out
	 * unless the list has a `post_content` entry, which puts the post body at
	 * that position. With no content fields, the body is post_content.
	 *
	 * @since  1.1.0
	 * @param  \WP_Post $post The post.
	 * @return string HTML content.
	 */
	private function get_post_content( \WP_Post $post ): string {
		$type_config    = $this->options['post_type_configs'][ $post->post_type ] ?? array();
		$content_fields = (array) ( $type_config['content_fields'] ?? array() );

		if ( empty( $content_fields ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter, not plugin-owned.
			return apply_filters( 'the_content', $post->post_content );
		}

		// Build body from configured content fields.
		$parts = array();

		foreach ( $content_fields as $field_path ) {
			if ( self::POST_CONTENT_FIELD === $field_path ) {
				if ( '' !== trim( $post->post_content ) ) {
					$parts[] = $post->post_content;
				}
				continue;
			}

			$value = $this->field_resolver->resolve( $post->ID, $field_path );

			if ( null === $value || '' === $value ) {
				continue;
			}

			// Convert to string if needed.
			if ( is_array( $value ) ) {
				$value = implode( "\n\n", array_filter( array_map( 'strval', $value ) ) );
			} else {
				$value = (string) $value;
			}

			// Wrap plain text in <p> tags if not already block-level HTML.
			if ( ! preg_match( '/^<(p|div|h[1-6]|ul|ol|table|blockquote|pre|figure|section|article)\b/i', trim( $value ) ) ) {
				$value = '<p>' . $value . '</p>';
			}

			// Prepend the ACF field label as an H2 heading when available.
			$label = $this->field_resolver->resolve_label( $post->ID, $field_path );
			if ( $label ) {
				$value = '<h2>' . esc_html( $label ) . '</h2>' . "\n\n" . $value;
			}

			$parts[] = $value;
		}

		$html = implode( "\n\n", $parts );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter, not plugin-owned.
		return apply_filters( 'the_content', $html );
	}

	/**
	 * Run a render callback with the post as the global $post.
	 *
	 * Shortcodes and blocks that render against the current post read it from
	 * the global, through get_the_ID() or get_post() with no argument.
	 * Generation runs outside the loop: under WP-CLI and cron there is no
	 * global post, and in an admin save or AJAX batch it can be a different
	 * one. Those callbacks then render against nothing, and the export
	 * carries their fallback text instead of what the page shows.
	 *
	 * setup_postdata() also sets the loop globals ($id, $authordata, $pages
	 * and the rest). Each one is put back as it was, or unset if it was
	 * absent, even if rendering throws.
	 *
	 * @since  1.8.0
	 * @param  \WP_Post          $post   The post being rendered.
	 * @param  \Closure():string $render The render callback.
	 * @return string
	 */
	private function with_post_context( \WP_Post $post, \Closure $render ): string {
		$names    = array( 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );
		$previous = array();

		foreach ( $names as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$previous[ $name ] = $GLOBALS[ $name ];
			}
		}

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in the finally block below.
		$GLOBALS['post'] = $post;
		setup_postdata( $post );

		try {
			return $render();
		} finally {
			foreach ( $names as $name ) {
				if ( array_key_exists( $name, $previous ) ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Restoring core's loop globals.
					$GLOBALS[ $name ] = $previous[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	/**
	 * Run a render callback with core's oEmbed auto-discovery switched off.
	 *
	 * WP_Embed::autoembed() turns a URL on its own line (including every
	 * block-editor embed) into the provider's HTML. During export that is
	 * expensive and the output is thrown away. Any embed not already in the
	 * post-meta cache costs a live HTTP request (a loopback request for the
	 * site's own URLs). The result is usually an <iframe>, which the converter
	 * strips to nothing. Left alone, the URL survives as text in the Markdown.
	 *
	 * Only autoembed is removed. Explicit [embed] shortcodes, do_blocks() and
	 * every other the_content callback run as before. The callback is restored
	 * at its original priority even if rendering throws. Re-adding places it
	 * last among that priority's callbacks, which matters only if another
	 * callback at priority 8 is added mid-export.
	 *
	 * @since  1.7.4
	 * @param  \WP_Post          $post   The post being rendered.
	 * @param  \Closure():string $render The render callback.
	 * @return string
	 */
	private function without_autoembed( \WP_Post $post, \Closure $render ): string {
		$wp_embed = $GLOBALS['wp_embed'] ?? null;

		if ( ! is_object( $wp_embed ) ) {
			return $render();
		}

		$callback = array( $wp_embed, 'autoembed' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core WP filter, not plugin-owned.
		$priority = has_filter( 'the_content', $callback );

		/**
		 * Filter whether oEmbed auto-discovery runs while generating Markdown.
		 *
		 * Off by default: it makes an HTTP request per uncached embed, and the
		 * iframes most providers return convert to nothing. Return true to
		 * keep it, for example where tweet or post embeds carry text you want
		 * exported.
		 *
		 * @since  1.7.4
		 * @param  bool     $autoembed Default false.
		 * @param  \WP_Post $post      The post being rendered.
		 */
		if ( false === $priority || apply_filters( 'markdown_for_agents_autoembed', false, $post ) ) {
			return $render();
		}

		remove_filter( 'the_content', $callback, (int) $priority );

		try {
			return $render();
		} finally {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Restoring a core callback.
			add_filter( 'the_content', $callback, (int) $priority );
		}
	}

	/**
	 * Run a render callback with REQUEST_URI pointing at the post's permalink.
	 *
	 * Generation usually runs inside an admin request (the block editor's
	 * meta-box save, an AJAX batch), and core builds pagination and other
	 * self-links from REQUEST_URI via get_pagenum_link() and add_query_arg().
	 * Without this, a Query Loop's page links export as
	 * `wp-admin/post.php?…&meta-box-loader-nonce=…`, leaking a nonce and
	 * sending agents to the editor. The original value, or its absence under
	 * WP-CLI and cron, is restored afterwards.
	 *
	 * @since  1.7.3
	 * @param  \WP_Post         $post   The post being rendered.
	 * @param  \Closure():string $render The render callback.
	 * @return string
	 */
	private function render_as_permalink_request( \WP_Post $post, \Closure $render ): string {
		$permalink = get_permalink( $post );
		$path      = is_string( $permalink ) ? wp_parse_url( $permalink, PHP_URL_PATH ) : null;

		if ( ! is_string( $path ) || '' === $path ) {
			$path = '/';
		}

		$had_uri  = array_key_exists( 'REQUEST_URI', $_SERVER );
		$original = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved verbatim and restored, never output.

		$_SERVER['REQUEST_URI'] = $path;

		try {
			return $render();
		} finally {
			if ( $had_uri ) {
				$_SERVER['REQUEST_URI'] = $original;
			} else {
				unset( $_SERVER['REQUEST_URI'] );
			}
		}
	}

	/**
	 * Regenerate archives for every public taxonomy term the post belongs to.
	 *
	 * @since  1.1.0
	 * @since  1.8.0 Added `$existing_only`.
	 * @param  int  $post_id       The post ID.
	 * @param  bool $existing_only Skip terms whose archive file does not exist yet.
	 */
	private function regenerate_term_archives( int $post_id, bool $existing_only = false ): void {
		$taxonomies = array_keys( get_taxonomies( array( 'public' => true ) ) );

		foreach ( $taxonomies as $taxonomy ) {
			$terms = wp_get_post_terms( $post_id, $taxonomy );

			if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( $existing_only && ! file_exists( $this->taxonomy_generator->get_export_path( $term ) ) ) {
					continue;
				}

				$this->taxonomy_generator->generate_term( $term );
			}
		}
	}

	/**
	 * Refresh existing term archives after a post stops being exportable,
	 * when auto_generate is off.
	 *
	 * With auto_generate on, on_save_post regenerates the archives on the same
	 * save, so this does nothing. With it off, archives already on disk would
	 * keep listing the post's title and excerpt until the next manual run.
	 * Only existing archives are rewritten: auto_generate being off means the
	 * site does not want new files created on save.
	 *
	 * @since  1.8.0
	 * @param  int $post_id The post ID.
	 */
	private function refresh_existing_term_archives( int $post_id ): void {
		if ( ! empty( $this->options['auto_generate'] ) || null === $this->taxonomy_generator ) {
			return;
		}

		$this->regenerate_term_archives( $post_id, true );
	}

	/**
	 * Build a Markdown "## Topics" section with linked taxonomy terms.
	 *
	 * Returns an empty string if the post has no terms in any taxonomy.
	 * Only called when the `include_taxonomy_topics` option is enabled.
	 *
	 * @since  1.2.0
	 * @param  \WP_Post $post The post.
	 * @return string Markdown fragment, or '' if nothing to show.
	 */
	private function build_topics_section( \WP_Post $post ): string {
		$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
		$lines      = array();

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_the_terms( $post->ID, $taxonomy->name );

			if ( ! is_array( $terms ) || empty( $terms ) ) {
				continue;
			}

			$links = array();

			foreach ( $terms as $term ) {
				$link = get_term_link( $term );

				if ( ! is_string( $link ) ) {
					continue;
				}

				$name    = html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$url     = LinkRewriter::markdown_url( $link );
				$links[] = "[{$name}]({$url})";
			}

			if ( empty( $links ) ) {
				continue;
			}

			$lines[] = '**' . wp_specialchars_decode( (string) $taxonomy->label, ENT_QUOTES ) . ':** ' . implode( ', ', $links );
		}

		if ( empty( $lines ) ) {
			return '';
		}

		return "## Topics\n\n" . implode( "\n\n", $lines );
	}

	/**
	 * Check whether a post is eligible for export.
	 *
	 * @since  1.0.0
	 * @param  \WP_Post $post The post to check.
	 * @return bool
	 */
	private function is_eligible( \WP_Post $post ): bool {
		return ExportPolicy::is_eligible( $post, $this->options );
	}
}

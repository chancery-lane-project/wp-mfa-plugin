<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Generator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates and manages Markdown archive files for taxonomy terms.
 *
 * File path pattern: {export_dir}/taxonomy/{taxonomy}/{term-slug}.md
 *
 * @since  1.1.0
 * @package Tclp\WpMarkdownForAgents\Generator
 */
class TaxonomyArchiveGenerator {

	/**
	 * @since  1.1.0
	 * @param  array<string, mixed> $options        Plugin options.
	 * @param  YamlFormatter        $yaml_formatter Serialises frontmatter to YAML.
	 * @param  FileWriter           $file_writer    Handles filesystem I/O.
	 */
	public function __construct(
		private readonly array $options,
		private readonly YamlFormatter $yaml_formatter,
		private readonly FileWriter $file_writer,
	) {}

	/**
	 * Return the full filesystem path for a term's Markdown archive file.
	 *
	 * Path pattern: {export_dir}/taxonomy/{taxonomy}/{term-slug}.md
	 * Both segments are passed through sanitize_file_name().
	 *
	 * @since  1.1.0
	 * @param  \WP_Term $term The term.
	 * @return string
	 */
	public function get_export_path( \WP_Term $term ): string {
		$base = \Tclp\WpMarkdownForAgents\Core\Options::get_export_base( $this->options );

		return $base . DIRECTORY_SEPARATOR
			. str_replace( '/', DIRECTORY_SEPARATOR, ExportPolicy::term_relative_path( $term->taxonomy, $term->slug ) );
	}

	/**
	 * Generate and write the Markdown archive file for a term.
	 *
	 * @since  1.1.0
	 * @param  \WP_Term $term The term.
	 * @return bool True on success.
	 */
	public function generate_term( \WP_Term $term ): bool {
		$posts = $this->get_term_posts( $term );

		$frontmatter = array(
			'title'      => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			'type'       => 'taxonomy_archive',
			'taxonomy'   => $term->taxonomy,
			'slug'       => $term->slug,
			'term_id'    => $term->term_id,
			'permalink'  => get_term_link( $term ),
			'post_count' => count( $posts ),
		);

		$modified = $this->newest_modified( $posts );
		if ( '' !== $modified ) {
			$frontmatter['modified'] = $modified;
		}

		if ( '' !== $term->description ) {
			$frontmatter['description'] = $term->description;
		}

		/**
		 * Modify the frontmatter array for a taxonomy archive before serialisation.
		 *
		 * @since  1.1.0
		 * @param  array<string, mixed> $frontmatter The frontmatter array.
		 * @param  \WP_Term             $term        The term.
		 */
		$frontmatter = (array) apply_filters( 'markdown_for_agents_taxonomy_frontmatter', $frontmatter, $term );

		$yaml    = $this->yaml_formatter->format( $frontmatter );
		$body    = $this->build_body( $term, $posts );
		$content = $yaml . "\n" . $body;

		$path   = $this->get_export_path( $term );
		$result = $this->file_writer->write( $path, $content );

		if ( $result ) {
			/**
			 * Fired after a taxonomy archive Markdown file is successfully written.
			 *
			 * @since  1.6.0
			 * @param  string   $path The filesystem path to the written file.
			 * @param  \WP_Term $term The term.
			 */
			do_action( 'markdown_for_agents_taxonomy_file_generated', $path, $term );
		}

		return $result;
	}

	/**
	 * Delete the archive file for a term.
	 *
	 * Returns false (not an error) if the file does not exist.
	 *
	 * @since  1.1.0
	 * @param  \WP_Term $term The term.
	 * @return bool True if deleted, false if file was not found or deletion failed.
	 */
	public function delete_term_file( \WP_Term $term ): bool {
		$path = $this->get_export_path( $term );

		if ( ! file_exists( $path ) ) {
			return false;
		}

		$result = $this->file_writer->delete( $path );

		if ( $result ) {
			/**
			 * Fired after a taxonomy archive Markdown file is deleted.
			 *
			 * @since  1.6.0
			 * @param  string   $path The filesystem path of the deleted file.
			 * @param  \WP_Term $term The term.
			 */
			do_action( 'markdown_for_agents_taxonomy_file_deleted', $path, $term );
		}

		return $result;
	}

	/**
	 * Hook callback for delete_term — removes the term's archive file.
	 *
	 * @since  1.1.0
	 * @param  int      $term_id      Term ID.
	 * @param  int      $tt_id        Term taxonomy ID.
	 * @param  string   $taxonomy     Taxonomy slug.
	 * @param  \WP_Term $deleted_term The deleted term object.
	 */
	public function on_delete_term( int $term_id, int $tt_id, string $taxonomy, \WP_Term $deleted_term ): void {
		$this->delete_term_file( $deleted_term );
	}

	/**
	 * Generate archives for all public taxonomy terms (or one taxonomy).
	 *
	 * @since  1.1.0
	 * @param  string $taxonomy Optional. Limit to one taxonomy slug.
	 * @return array{success: int, skipped: int, failed: int}
	 */
	public function generate_all( string $taxonomy = '' ): array {
		$results    = array( 'success' => 0, 'skipped' => 0, 'failed' => 0 );
		$taxonomies = $taxonomy
			? array( $taxonomy )
			: array_keys( get_taxonomies( array( 'public' => true ) ) );

		foreach ( $taxonomies as $tax ) {
			$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) );

			if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
				continue;
			}

			foreach ( $terms as $term ) {
				if ( $this->generate_term( $term ) ) {
					++$results['success'];
				} else {
					++$results['failed'];
				}
			}
		}

		return $results;
	}

	// -----------------------------------------------------------------------
	// Private helpers
	// -----------------------------------------------------------------------

	/**
	 * Fetch all exportable posts in a term, batched to avoid memory exhaustion.
	 *
	 * Password-protected and excluded posts are left out: their titles and
	 * excerpts must not leak through the archive once their own export is
	 * withheld.
	 *
	 * @since  1.1.0
	 * @since  1.8.0 Leaves out password-protected and excluded posts.
	 * @param  \WP_Term $term The term.
	 * @return \WP_Post[]
	 */
	private function get_term_posts( \WP_Term $term ): array {
		$batch_size = 100;
		$offset     = 0;
		$all_posts  = array();

		do {
			$posts = get_posts( // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page
				array(
					'post_type'      => ExportPolicy::enabled_post_types( $this->options ),
					'post_status'    => 'publish',
					'has_password'   => false,
					'posts_per_page' => $batch_size,
					'offset'         => $offset,
					'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
						array(
							'taxonomy' => $term->taxonomy,
							'field'    => 'term_id',
							'terms'    => $term->term_id,
						),
					),
					'orderby'        => 'date',
					'order'          => 'DESC',
					'no_found_rows'  => true,
				)
			);

			// has_password is repeated here so the rule does not depend on the query alone.
			$listed    = array_filter(
				$posts,
				fn ( \WP_Post $post ): bool => '' === $post->post_password
					&& ! get_post_meta( $post->ID, '_markdown_for_agents_excluded', true )
			);
			$all_posts = array_merge( $all_posts, array_values( $listed ) );
			$offset   += $batch_size;
		} while ( count( $posts ) === $batch_size );

		return $all_posts;
	}

	/**
	 * The newest modified date among the listed posts, as ISO 8601 UTC.
	 *
	 * The archive changes whenever one of its posts does, so this is its own
	 * modified date. Only listed posts count: a withheld post's date would
	 * show that it changed.
	 *
	 * @since  1.8.1
	 * @param  \WP_Post[] $posts The posts the archive lists.
	 * @return string Empty when no listed post has a date.
	 */
	private function newest_modified( array $posts ): string {
		$newest = '';

		foreach ( $posts as $post ) {
			$date = $post->post_modified_gmt;
			// MySQL datetimes in one format compare correctly as strings.
			if ( '0000-00-00 00:00:00' !== $date && $date > $newest ) {
				$newest = $date;
			}
		}

		return '' === $newest ? '' : str_replace( ' ', 'T', $newest ) . 'Z';
	}

	/**
	 * Build the Markdown body for a term archive.
	 *
	 * @since  1.1.0
	 * @param  \WP_Term    $term  The term.
	 * @param  \WP_Post[]  $posts Published posts in this term.
	 * @return string
	 */
	private function build_body( \WP_Term $term, array $posts ): string {
		$name  = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
		$count = count( $posts );

		$lines = array(
			'# ' . $name,
			'',
			'Posts in this archive: ' . $count,
			'',
		);

		$enabled_post_types = ExportPolicy::enabled_post_types( $this->options );

		foreach ( $posts as $post ) {
			$title   = wp_strip_all_tags( $post->post_title );
			$excerpt = wp_strip_all_tags( $post->post_excerpt );

			$url = (string) get_permalink( $post->ID );

			if ( in_array( $post->post_type, $enabled_post_types, true ) ) {
				$url = LinkRewriter::markdown_url( $url );
			}

			$line = '- [' . $title . '](' . $url . ')';

			if ( '' !== $excerpt ) {
				$line .= ' — ' . $excerpt;
			}

			$lines[] = $line;
		}

		return implode( "\n", $lines ) . "\n";
	}
}

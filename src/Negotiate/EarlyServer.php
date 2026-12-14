<?php

declare(strict_types=1);

namespace Tclp\WpMarkdownForAgents\Negotiate;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Tclp\WpMarkdownForAgents\Core\Options;
use Tclp\WpMarkdownForAgents\Stats\AccessLogger;
use Tclp\WpMarkdownForAgents\Stats\StatsRepository;

/**
 * Serves Markdown before other plugins, the theme and the main query load.
 *
 * Opt-in. Nothing here runs unless the site owner copies the loader in
 * mu-plugins/markdown-for-agents-early.php into wp-content/mu-plugins/. The
 * loader requires early-serve.php, which hooks bootstrap() to
 * muplugins_loaded: after every must-use plugin, before regular plugins.
 *
 * A Markdown request it can answer is answered there, with the same trigger
 * rules, statistics and headers as Negotiator (all through
 * MarkdownResponder), so the request never loads the rest of WordPress. A
 * request it cannot answer carries on and Negotiator handles it as usual.
 *
 * Without the main query it finds the export file from the URL path, and
 * serves it only if the permalink in the file's own front matter is the path
 * asked for. It cannot apply the filters in UNAPPLIED_FILTERS, so it stands
 * aside while anything hooks them. Filters added by regular plugins or the
 * theme have not loaded yet, so it also stands aside once a full request has
 * seen one of them hook APPLIED_FILTERS; see record_guard().
 *
 * @since  1.8.0
 * @package Tclp\WpMarkdownForAgents\Negotiate
 */
class EarlyServer {

	/**
	 * X-Markdown-Source value for responses served early.
	 */
	public const SOURCE = 'markdown-for-agents-early';

	/**
	 * Autoloaded option holding the guard:
	 * array{hooked?: string[], checked?: int, reset?: string}.
	 * `hooked` is absent until a full request has checked the filters; early
	 * serving stays off until then. `hooked` only grows; reset_guard() drops it
	 * and sets a new `reset` token, which stops a request that started before
	 * the reset from recording what it saw.
	 */
	public const GUARD_OPTION = 'markdown_for_agents_early_guard';

	/**
	 * Filters the early route applies itself, through MarkdownResponder::send().
	 * Must-use plugins have loaded, so their callbacks are honoured; a callback
	 * from a regular plugin or the theme makes it stand aside.
	 *
	 * @var string[]
	 */
	public const APPLIED_FILTERS = array(
		'markdown_for_agents_content_signal',
		'markdown_for_agents_cache_headers',
	);

	/**
	 * Filters the early route never applies: it has no main query, post object
	 * or canonical URL. Any callback, a must-use plugin's included, makes it
	 * stand aside.
	 *
	 * @var string[]
	 */
	public const UNAPPLIED_FILTERS = array(
		'markdown_for_agents_serve_enabled',
		'markdown_for_agents_serve_post_types',
		'markdown_for_agents_serve_taxonomies',
		'markdown_for_agents_canonical_url',
		'markdown_for_agents_export_path',
		'markdown_for_agents_post_relative_path',
		'get_canonical_url',
	);

	/**
	 * Every filter that changes what is served or how.
	 *
	 * @var string[]
	 */
	public const GUARDED_FILTERS = array( ...self::APPLIED_FILTERS, ...self::UNAPPLIED_FILTERS );

	/**
	 * Name recorded in the guard when the export directory a full request
	 * resolves differs from the one resolved at muplugins_loaded, i.e. a
	 * regular plugin or the theme filters `upload_dir`.
	 */
	public const MOVED_EXPORT_BASE = 'upload_dir';

	/**
	 * Most bytes of a file read while looking for the end of its front matter.
	 */
	private const FRONT_MATTER_MAX_BYTES = 16384;

	/**
	 * @since  1.8.0
	 * @param  array<string, mixed> $options     Plugin options.
	 * @param  AgentDetector        $detector    Detector built from the options.
	 * @param  MarkdownResponder    $responder   Shared response sender and logger.
	 * @param  string               $export_base Absolute path of the export directory.
	 * @param  string               $home_path   Path of the home URL, e.g. '' or '/blog'.
	 */
	public function __construct(
		private readonly array $options,
		private readonly AgentDetector $detector,
		private readonly MarkdownResponder $responder,
		private readonly string $export_base,
		private readonly string $home_path = ''
	) {}

	/**
	 * Entry point, hooked to muplugins_loaded by early-serve.php.
	 *
	 * Every front-end GET or HEAD snapshots the guarded filters, so a request
	 * that goes on to load fully can tell which callbacks came from regular
	 * plugins or the theme. Then, if the request asks for Markdown, it tries
	 * to serve the file and exit.
	 *
	 * @since  1.8.0
	 */
	public static function bootstrap(): void {
		// Front-end GET and HEAD only. The guard is recorded on the same
		// requests: WP-CLI with --skip-plugins, or a theme that adds a filter
		// only outside wp-admin, would otherwise record a clear guard that is
		// wrong for the front end.
		if ( is_multisite() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'WP_ADMIN' ) && WP_ADMIN ) || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		$method = strtoupper( sanitize_text_field( self::request_value( $_SERVER, 'REQUEST_METHOD', 'GET' ) ) );
		if ( 'GET' !== $method && 'HEAD' !== $method ) {
			return;
		}

		// Public content-negotiation parameter on anonymous frontend requests — nonces are not applicable here.
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$path      = (string) wp_parse_url( esc_url_raw( self::request_value( $_SERVER, 'REQUEST_URI', '/' ) ), PHP_URL_PATH );
		$home_path = rtrim( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ), '/' );
		if ( ! self::is_front_end_path( $path, $home_path ) ) {
			return;
		}

		$options    = Options::get();
		$early_base = Options::get_export_base( $options );
		$before     = self::callback_counts();
		$token      = self::guard_token( get_option( self::GUARD_OPTION ) );
		add_action(
			'wp_loaded',
			static function () use ( $before, $early_base, $token ): void {
				// get_export_base() above cached the uploads directory for
				// this request, and a cached value only has the `upload_dir`
				// filter re-applied. Working it out again also sees a regular
				// plugin or the theme that moves it another way (the
				// upload_path option, the UPLOADS constant), and gives the
				// rest of the request the right value.
				wp_upload_dir( null, false, true );
				self::record_guard( $before, $early_base, Options::get_export_base(), $token );
			},
			PHP_INT_MAX
		);

		// The home page has no export of its own to find.
		if ( '/' === self::strip_home( $path, $home_path ) ) {
			return;
		}

		// Public content-negotiation parameter on anonymous frontend requests — nonces are not applicable here.
		if ( self::has_other_query_vars( $_GET ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		global $wpdb;
		$detector = new AgentDetector( $options );
		$server   = new self(
			$options,
			$detector,
			new MarkdownResponder( $detector, new AccessLogger( new StatsRepository( $wpdb ) ) ),
			$early_base,
			$home_path
		);

		$server->maybe_serve(
			$path,
			$method,
			sanitize_text_field( self::request_value( $_SERVER, 'HTTP_ACCEPT' ) ),
			sanitize_text_field( self::request_value( $_SERVER, 'HTTP_USER_AGENT' ) ),
			sanitize_key( self::request_value( $_GET, 'output_format' ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	/**
	 * Whether a request path is one early serving should look at: not
	 * wp-admin, wp-json or another wp-* path, and not a PHP file. Allows for
	 * a home URL with a path, such as /blog/wp-json/.
	 *
	 * @since  1.8.0
	 * @param  string $path      Request path.
	 * @param  string $home_path Path of the home URL, e.g. '' or '/blog'.
	 */
	public static function is_front_end_path( string $path, string $home_path ): bool {
		return ! str_starts_with( $path, '/wp-' )
			&& ! str_starts_with( self::strip_home( $path, $home_path ), '/wp-' )
			&& ! str_contains( $path, '.php' );
	}

	/**
	 * Whether the query string carries anything besides output_format.
	 *
	 * A query variable can change what WordPress shows at a path (?s=, ?p=,
	 * ?feed=, ?preview=), and plugins register their own after this runs.
	 * Without the main query the early route cannot tell which ones matter, so
	 * it leaves every such request to WordPress.
	 *
	 * @since  1.8.0
	 * @param  array<int|string, mixed> $query $_GET.
	 */
	public static function has_other_query_vars( array $query ): bool {
		unset( $query['output_format'] );

		return array() !== $query;
	}

	/**
	 * A request value as the client sent it.
	 *
	 * At muplugins_loaded, wp_magic_quotes() has not run yet (it runs after
	 * plugins_loaded), so the superglobals are not slashed. wp_unslash() here
	 * would strip backslashes the client really sent, and an agent would be
	 * labelled differently from the same request served through Negotiator.
	 *
	 * @since  1.8.0
	 * @param  array<string, mixed> $source  $_SERVER or $_GET.
	 * @param  string               $key     Key to read.
	 * @param  string               $fallback Value when the key is absent or not a string.
	 */
	private static function request_value( array $source, string $key, string $fallback = '' ): string {
		return isset( $source[ $key ] ) && is_string( $source[ $key ] ) ? $source[ $key ] : $fallback;
	}

	/**
	 * A request path relative to the home URL's path, always starting with '/'.
	 *
	 * @since  1.8.0
	 * @param  string $path      Request path.
	 * @param  string $home_path Path of the home URL, e.g. '' or '/blog'.
	 */
	private static function strip_home( string $path, string $home_path ): string {
		if ( '' !== $home_path && ( $path === $home_path || str_starts_with( $path, $home_path . '/' ) ) ) {
			$path = substr( $path, strlen( $home_path ) );
		}

		return '/' . ltrim( $path, '/' );
	}

	/**
	 * Serve the request's Markdown if it asks for it and a matching export
	 * exists. Exits after sending; returns false when it did not serve.
	 *
	 * @since  1.8.0
	 * @param  string $path      Request path, e.g. '/2026/10/a-post/'.
	 * @param  string $method    'GET' or 'HEAD'.
	 * @param  string $accept    Sanitised Accept header.
	 * @param  string $ua        Sanitised User-Agent header.
	 * @param  string $format_qp Sanitised output_format query value.
	 * @return bool False when the request is left to WordPress.
	 */
	public function maybe_serve( string $path, string $method, string $accept, string $ua, string $format_qp ): bool {
		if ( ! self::guard_is_clear() ) {
			return false;
		}

		$access_method = MarkdownResponder::access_method( $this->detector, $accept, $ua, $format_qp );
		if ( null === $access_method ) {
			return false;
		}

		$match = $this->resolve( $path );
		if ( null === $match ) {
			return false;
		}

		$this->responder->log_access( $match['object_id'], $match['object_type'], $ua, $method, $access_method );
		$this->responder->send( $match['file'], $access_method, $match['permalink'], self::SOURCE );

		return true;
	}

	/**
	 * Find the export file for a request path.
	 *
	 * Candidates follow ExportPolicy's default layout: for each enabled post
	 * type, {type}/{last segment}.md and, for nested paths,
	 * {type}/{full path}.md, then the full path with leading segments
	 * dropped one at a time. The shorter paths find children of a
	 * hierarchical post type whose URL starts with a rewrite base:
	 * /city/lagos/trends/ is exported to city/lagos/trends.md. Then, for
	 * each taxonomy directory present,
	 * taxonomy/{taxonomy}/{last segment}.md. They are tried in that order and
	 * the taxonomy directories are only listed if no post matches, because
	 * every file-system call counts on hosts with slow storage. A candidate is
	 * accepted only if it is a file inside the export directory whose front
	 * matter permalink has the same path as the request, ignoring a trailing
	 * slash.
	 *
	 * @since  1.8.0
	 * @since  1.8.1 Leaves a path with several dots in one segment to WordPress.
	 * @param  string $path Request path.
	 * @return array{file: string, permalink: string, object_id: int, object_type: string}|null
	 */
	public function resolve( string $path ): ?array {
		$path     = rawurldecode( $path );
		$relative = self::strip_home( $path, $this->home_path );

		$segments = array_values( array_filter( explode( '/', trim( $relative, '/' ) ), 'strlen' ) );
		if ( ! $segments ) {
			return null;
		}

		// For a name with two or more separate dots, sanitize_file_name()
		// checks the current user's capabilities, and wp_get_current_user()
		// does not exist until pluggable.php loads, after must-use plugins.
		// WordPress slugs have no dots, so no export is missed.
		if ( preg_grep( '/\.[^.]+\./', $segments ) ) {
			return null;
		}

		$base = realpath( $this->export_base );
		if ( false === $base ) {
			return null;
		}

		$want = rtrim( $path, '/' );
		foreach ( $this->candidates( $base, $segments ) as $candidate ) {
			$file = realpath( $base . '/' . $candidate );
			if ( false === $file || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) ) {
				continue;
			}

			$front = self::front_matter( $file );
			if ( null === $front || ! isset( $front['permalink'] ) ) {
				continue;
			}

			if ( rtrim( rawurldecode( (string) wp_parse_url( $front['permalink'], PHP_URL_PATH ) ), '/' ) !== $want ) {
				continue;
			}

			$is_term   = 'taxonomy_archive' === ( $front['type'] ?? '' );
			$object_id = (int) ( $is_term ? ( $front['term_id'] ?? 0 ) : ( $front['wpid'] ?? 0 ) );

			// WordPress shows the blog index at the posts page's URL, and
			// Negotiator serves nothing there (is_singular() is false).
			if ( ! $is_term && $object_id > 0 && $object_id === self::posts_page_id() ) {
				return null;
			}

			return array(
				'file'        => $file,
				'permalink'   => esc_url_raw( $front['permalink'] ),
				'object_id'   => $object_id,
				'object_type' => $is_term ? StatsRepository::OBJECT_TERM : StatsRepository::OBJECT_POST,
			);
		}

		return null;
	}

	/**
	 * Candidate export paths, relative to the export directory, in the order
	 * resolve() tries them. Generated lazily so the taxonomy directories are
	 * listed only when every post candidate has failed.
	 *
	 * @since  1.8.0
	 * @param  string   $base     Real path of the export directory.
	 * @param  string[] $segments Request path segments.
	 * @return \Generator<int, string>
	 */
	private function candidates( string $base, array $segments ): \Generator {
		$clean = array_map( 'sanitize_file_name', $segments );
		$last  = (string) end( $clean );

		// Last segment first, then the full path, then the full path less
		// one leading segment at a time (the rewrite base of a hierarchical
		// post type, which can itself be more than one segment).
		$relative = array( $last );
		for ( $i = 0, $count = count( $clean ); $i < $count - 1; $i++ ) {
			$relative[] = implode( '/', array_slice( $clean, $i ) );
		}

		$seen = array();
		foreach ( (array) ( $this->options['post_types'] ?? array() ) as $type ) {
			$type = sanitize_file_name( (string) $type );
			foreach ( $relative as $path ) {
				$candidate = $type . '/' . $path . '.md';
				if ( ! isset( $seen[ $candidate ] ) ) {
					$seen[ $candidate ] = true;
					yield $candidate;
				}
			}
		}

		$taxonomies = is_dir( $base . '/taxonomy' ) ? scandir( $base . '/taxonomy' ) : false;
		foreach ( false === $taxonomies ? array() : $taxonomies as $taxonomy ) {
			if ( '.' !== $taxonomy[0] ) {
				yield 'taxonomy/' . $taxonomy . '/' . $last . '.md';
			}
		}
	}

	/**
	 * Read the scalar fields of a file's YAML front matter.
	 *
	 * Only top-level `key: value` lines are read, which is all resolve() needs.
	 * The file is read a line at a time and closed at the end of the front
	 * matter, so the body is never read.
	 *
	 * @since  1.8.0
	 * @param  string $file Absolute path.
	 * @return array<string, string>|null Null when the file has no complete front matter.
	 */
	private static function front_matter( string $file ): ?array {
		// A directory or unreadable file is simply not a match, so the warning is silenced.
		$handle = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $handle ) {
			return null;
		}

		$fields = null;
		$read   = 0;
		// On a directory fopen() succeeds and the first read fails with a warning.
		$line = @fgets( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false !== $line && '---' === rtrim( $line, "\r\n" ) ) {
			$found = array();
			while ( false !== ( $line = fgets( $handle ) ) && $read < self::FRONT_MATTER_MAX_BYTES ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$read += strlen( $line );
				$line  = rtrim( $line, "\r\n" );
				if ( '---' === $line ) {
					$fields = $found;
					break;
				}
				if ( preg_match( '/^([a-z_]+):[ \t]*(.*?)[ \t]*$/', $line, $m ) && '' !== $m[2] ) {
					$value          = $m[2];
					$quoted         = strlen( $value ) > 1 && '"' === $value[0] && '"' === substr( $value, -1 );
					$found[ $m[1] ] = $quoted ? stripcslashes( substr( $value, 1, -1 ) ) : $value;
				}
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		return $fields;
	}

	/**
	 * The page set as the posts page, or 0 when the front page shows posts.
	 *
	 * @since  1.8.0
	 */
	private static function posts_page_id(): int {
		return 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_for_posts' ) : 0;
	}

	/**
	 * Whether early serving may answer: a full request has checked the guarded
	 * filters and recorded none, and nothing hooks a filter the early route
	 * cannot apply. Called at muplugins_loaded, so any callback present now
	 * comes from a must-use plugin.
	 *
	 * @since  1.8.0
	 */
	public static function guard_is_clear(): bool {
		$guard = get_option( self::GUARD_OPTION );
		if ( ! is_array( $guard ) || ! isset( $guard['hooked'] ) || array() !== $guard['hooked'] ) {
			return false;
		}

		return array() === array_filter( self::callback_counts( self::UNAPPLIED_FILTERS ) );
	}

	/**
	 * Switch early serving off until the next full front-end request checks
	 * the filters again. Hooked to plugin activation and deactivation, theme
	 * switches and updates, which can add or remove filters.
	 *
	 * The option is replaced, not deleted: the new token tells record_guard()
	 * on a request already under way, which loaded the old plugins or theme,
	 * not to write what it saw.
	 *
	 * @since  1.8.0
	 */
	public static function reset_guard(): void {
		update_option( self::GUARD_OPTION, array( 'reset' => bin2hex( random_bytes( 8 ) ) ), true );
	}

	/**
	 * The reset token in a guard value, or '' when it has none.
	 *
	 * @since  1.8.0
	 * @param  mixed $guard Value of GUARD_OPTION.
	 */
	public static function guard_token( mixed $guard ): string {
		return is_array( $guard ) && is_string( $guard['reset'] ?? null ) ? $guard['reset'] : '';
	}

	/**
	 * The filters listed in a guard value, or null when it has no valid list.
	 *
	 * @since  1.8.0
	 * @param  mixed $guard Value of GUARD_OPTION.
	 * @return string[]|null
	 */
	private static function guard_hooked( mixed $guard ): ?array {
		return is_array( $guard ) && is_array( $guard['hooked'] ?? null ) ? array_values( $guard['hooked'] ) : null;
	}

	/**
	 * The guard as stored now, read past the options cache: this request's
	 * cached copy cannot show a reset made by another request since it started.
	 *
	 * @since  1.8.0
	 * @return mixed False when the option does not exist.
	 */
	private static function stored_guard(): mixed {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cached value is the one being checked against.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::GUARD_OPTION ) );

		return is_string( $raw ) ? maybe_unserialize( $raw ) : false;
	}

	/**
	 * Count the callbacks on each guarded filter.
	 *
	 * @since  1.8.0
	 * @param  string[]|null $hooks Filters to count; GUARDED_FILTERS when null.
	 * @return array<string, int>
	 */
	public static function callback_counts( ?array $hooks = null ): array {
		global $wp_filter;

		$counts = array();
		foreach ( $hooks ?? self::GUARDED_FILTERS as $hook ) {
			$count = 0;
			if ( isset( $wp_filter[ $hook ] ) && is_object( $wp_filter[ $hook ] ) ) {
				foreach ( (array) $wp_filter[ $hook ]->callbacks as $callbacks ) {
					$count += count( (array) $callbacks );
				}
			}
			$counts[ $hook ] = $count;
		}

		return $counts;
	}

	/**
	 * Record which guarded filters early serving cannot honour.
	 *
	 * Runs at wp_loaded on front-end requests that load fully, once regular
	 * plugins, the theme and init have run. A filter is recorded when:
	 *
	 * - it is in UNAPPLIED_FILTERS and has any callback;
	 * - it is in APPLIED_FILTERS and gained a callback after must-use plugins
	 *   (those in $before load on early requests too, so they are honoured);
	 * - MOVED_EXPORT_BASE, when the export directory differs from the one
	 *   resolved at muplugins_loaded.
	 *
	 * The list only grows: a plugin that hooks a filter for some visitors only
	 * must not have it cleared by another visitor's request, and the option is
	 * written only when something new is seen or it holds no valid list.
	 * reset_guard() starts it again.
	 *
	 * Nothing is written when the stored reset token differs from $token: a
	 * plugin or theme changed while this request ran, so what it saw is out of
	 * date. The next full request records the guard instead.
	 *
	 * A callback added after wp_loaded, for example inside a template_redirect
	 * callback, is not seen. The documentation says so.
	 *
	 * @since  1.8.0
	 * @param  array<string, int> $before     Counts taken at muplugins_loaded.
	 * @param  string             $early_base Export directory resolved at muplugins_loaded.
	 * @param  string             $late_base  Export directory resolved now.
	 * @param  string             $token      Reset token of the guard at muplugins_loaded.
	 */
	public static function record_guard( array $before, string $early_base, string $late_base, string $token = '' ): void {
		$seen = array();
		foreach ( self::callback_counts() as $hook => $count ) {
			$allowed = in_array( $hook, self::APPLIED_FILTERS, true ) ? ( $before[ $hook ] ?? 0 ) : 0;
			if ( $count > $allowed ) {
				$seen[] = $hook;
			}
		}
		if ( $early_base !== $late_base ) {
			$seen[] = self::MOVED_EXPORT_BASE;
		}

		$known = self::guard_hooked( get_option( self::GUARD_OPTION ) );
		if ( null !== $known && array() === array_diff( $seen, $known ) ) {
			return;
		}

		// Something to write, which is rare, so one uncached read is affordable.
		$stored = self::stored_guard();
		if ( self::guard_token( $stored ) !== $token ) {
			return;
		}

		$guard = array(
			'hooked'  => array_values( array_unique( array_merge( self::guard_hooked( $stored ) ?? array(), $seen ) ) ),
			'checked' => time(),
		);
		if ( '' !== $token ) {
			$guard['reset'] = $token;
		}

		update_option( self::GUARD_OPTION, $guard, true );
	}
}

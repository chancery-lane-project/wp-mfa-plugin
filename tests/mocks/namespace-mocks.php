<?php

/**
 * Namespace-scoped function stubs for unit tests.
 *
 * PHP resolves unqualified function calls by first checking the current
 * namespace, then falling back to the global namespace. Defining shims here
 * lets us intercept built-in PHP functions (like header()) that cannot be
 * overridden globally, without needing extensions such as runkit7.
 */

namespace {
    if ( defined( 'MARKDOWN_FOR_AGENTS_NAMESPACE_MOCKS_LOADED' ) ) {
        return;
    }
    define( 'MARKDOWN_FOR_AGENTS_NAMESPACE_MOCKS_LOADED', true );
}

namespace Tclp\WpMarkdownForAgents\Negotiate {
    /**
     * Namespace-scoped stub for PHP's header() built-in.
     *
     * Records sent headers in $GLOBALS['_mock_sent_headers'] so tests can
     * inspect them, without triggering "headers already sent" warnings that
     * PHPUnit converts to exceptions in CLI SAPI.
     */
    function header( string $header, bool $replace = true, int $response_code = 0 ): void {
        $GLOBALS['_mock_sent_headers'][] = $header;
    }

    /**
     * Namespace-scoped stubs for PHP's output-buffer built-ins.
     *
     * Model the buffer stack as $GLOBALS['_mock_ob_buffers'] so tests can
     * check buffered output is discarded without closing PHPUnit's own
     * buffer.
     */
    function ob_get_level(): int {
        return count( $GLOBALS['_mock_ob_buffers'] ?? [] );
    }

    function ob_end_clean(): bool {
        if ( empty( $GLOBALS['_mock_ob_buffers'] ) ) {
            return false;
        }
        array_pop( $GLOBALS['_mock_ob_buffers'] );
        return true;
    }

    /**
     * Namespace-scoped stub for PHP's readfile() built-in.
     *
     * Records the path and throws to prevent the subsequent exit() from
     * terminating the PHPUnit process.
     *
     * @throws \RuntimeException Always — caught by tests' try/catch wrappers.
     */
    function readfile( string $filename, bool $use_include_path = false, $context = null ): int|false {
        $GLOBALS['_mock_readfile_path'] = $filename;
        throw new \RuntimeException( 'readfile_mock: ' . $filename );
    }
}

namespace Tclp\WpMarkdownForAgents\CLI {
    /**
     * Namespace-scoped stub for PHP's usleep() built-in, so `--sleep` tests
     * record the pause instead of waiting for it.
     */
    function usleep( int $microseconds ): void {
        $GLOBALS['_mock_usleeps'][] = $microseconds;
    }
}

namespace WP_CLI\Utils {
    /**
     * Stand-in for WP-CLI's progress bar. Records the label, total and ticks
     * in $GLOBALS['_mock_progress_bars'] so tests can check what the user sees.
     */
    function make_progress_bar( string $message, int $count ): object {
        $index                                      = count( $GLOBALS['_mock_progress_bars'] ?? [] );
        $GLOBALS['_mock_progress_bars'][ $index ] = [
            'message'  => $message,
            'total'    => $count,
            'ticks'    => 0,
            'finished' => false,
        ];

        return new class( $index ) {
            public function __construct( private int $index ) {}

            public function tick( int $increment = 1 ): void {
                $GLOBALS['_mock_progress_bars'][ $this->index ]['ticks'] += $increment;
            }

            public function finish(): void {
                $GLOBALS['_mock_progress_bars'][ $this->index ]['finished'] = true;
            }
        };
    }
}

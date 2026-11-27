<?php
/**
 * CLI command logic (CORE-FR-007).
 *
 * @package Rotosix\CatalogRelay\Vendor\Core
 */

namespace Rotosix\CatalogRelay\Vendor\Core\Api;

use Rotosix\CatalogRelay\Vendor\Core\Exception\ApiError;
use Rotosix\CatalogRelay\Vendor\Core\Loader\ProductDescriptor;

/**
 * Commands of `wp <slug> jobs|plan|ledger ...`. Rules shared by all of them:
 * - `--format=json` prints exactly one JSON document on stdout; messages go to stderr; exit 0 on success (AC-007-3).
 * - A failure exits non-zero and, with `--format=json`, prints the error object `{code,message,data:{status}}` on
 *   stdout (AC-007-4).
 * - Starting commands return the job id at once; `--wait` drives the job in this process and the exit code reflects the
 *   final status (AC-007-5, see Operations::exitCode). A wait that gives up (`wait_timeout`, `wait_memory`) exits 5
 *   and its error data carries the `job_id`, which keeps running in the background.
 * - Authorisation: a plain shell (no --user) is trusted; with --user the capability is checked. Write commands are
 *   additionally refused when the product's filter `{p}core_cli_writes_allowed` returns false (degraded context);
 *   read-only commands skip that filter but keep the capability check (AC-007-8). `jobs status --wait` drives the job,
 *   so it counts as a write command.
 */
final class CliCommands {

	const FORMATS = array( 'table', 'json' );

	/**
	 * Exit code of a --wait that gave up while the job goes on in the background.
	 */
	const EXIT_WAIT_ABANDONED = 5;

	/**
	 * Product.
	 *
	 * @var ProductDescriptor
	 */
	private $d;

	/**
	 * Output.
	 *
	 * @var CliIo
	 */
	private $io;

	/**
	 * Constructor.
	 *
	 * @param ProductDescriptor $d  Product.
	 * @param CliIo             $io Output.
	 */
	public function __construct( ProductDescriptor $d, CliIo $io ) {
		$this->d  = $d;
		$this->io = $io;
	}

	/**
	 * `jobs status <id> [--wait]` (read-only without --wait).
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function jobsStatus( array $args, array $assoc ): void {
		$this->execute(
			empty( $assoc['wait'] ),
			$assoc,
			function () use ( $args, $assoc ) {
				$id = $this->id( $args, 'id' );
				$p  = Operations::jobStatus( $this->d, $id );
				if ( ! empty( $assoc['wait'] ) ) {
					$p = $this->waitFor( $id, $assoc );
				}
				return array( $p, ! empty( $assoc['wait'] ) ? Operations::exitCode( (string) $p['status'] ) : 0 );
			}
		);
	}

	/**
	 * `jobs pause|resume|cancel|recover <id>`.
	 *
	 * @param string $action Action.
	 * @param array  $args   Positional arguments.
	 * @param array  $assoc  Options.
	 * @return void
	 */
	public function jobsControl( string $action, array $args, array $assoc ): void {
		$this->execute(
			false,
			$assoc,
			function () use ( $action, $args ) {
				return array( Operations::jobControl( $this->d, $this->id( $args, 'id' ), $action ), 0 );
			}
		);
	}

	/**
	 * `plan show <id>` (read-only).
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function planShow( array $args, array $assoc ): void {
		$this->execute(
			true,
			$assoc,
			function () use ( $args ) {
				return array( Operations::planSummary( $this->d, $this->id( $args, 'id' ) ), 0 );
			}
		);
	}

	/**
	 * `plan confirm <id> --hash=<hash> [--wait]`.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function planConfirm( array $args, array $assoc ): void {
		$this->execute(
			false,
			$assoc,
			function () use ( $args, $assoc ) {
				$hash = isset( $assoc['hash'] ) ? (string) $assoc['hash'] : '';
				if ( '' === trim( $hash ) ) {
					throw new ApiError( 'missing_hash', __( 'Pass --hash=<hash> (the plan hash you reviewed).', 'catalogrelay' ), 400 );
				}
				return $this->started( Operations::planConfirm( $this->d, $this->id( $args, 'id' ), $hash ), $assoc );
			}
		);
	}

	/**
	 * `ledger rollback <batch_id> [--wait]`.
	 *
	 * @param array $args  Positional arguments.
	 * @param array $assoc Options.
	 * @return void
	 */
	public function ledgerRollback( array $args, array $assoc ): void {
		$this->execute(
			false,
			$assoc,
			function () use ( $args, $assoc ) {
				return $this->started( Operations::ledgerRollback( $this->d, $this->id( $args, 'batch_id' ) ), $assoc );
			}
		);
	}

	/**
	 * Result of a command that starts a job: the id at once, or the final progress with --wait.
	 *
	 * @param array $started {job_id, status}.
	 * @param array $assoc   Options.
	 * @return array {row, exit}
	 */
	private function started( array $started, array $assoc ): array {
		if ( empty( $assoc['wait'] ) ) {
			return array( $started, 0 );
		}
		$this->io->err( sprintf( /* translators: %d: job id */ __( 'Job %d started, waiting for it to finish...', 'catalogrelay' ), $started['job_id'] ) );
		$p = $this->waitFor( (int) $started['job_id'], $assoc );
		return array( array( 'job_id' => $started['job_id'] ) + $p, Operations::exitCode( (string) $p['status'] ) );
	}

	/**
	 * Drive a job to a settled state.
	 *
	 * @param int   $id    Job.
	 * @param array $assoc Options (timeout).
	 * @return array Progress.
	 * @throws ApiError When the wait gives up (with the job id in its data).
	 */
	private function waitFor( int $id, array $assoc ): array {
		try {
			return Operations::wait( $this->d, $id, isset( $assoc['timeout'] ) ? max( 0, (int) $assoc['timeout'] ) : 0 );
		} catch ( ApiError $e ) {
			throw new ApiError( $e->errorCode(), $e->getMessage(), $e->status(), array( 'job_id' => $id ) + $e->data() );
		}
	}

	/**
	 * Parse a positive integer positional argument.
	 *
	 * @param array  $args Positional arguments.
	 * @param string $name Argument name for the message.
	 * @return int
	 * @throws ApiError When missing or not a positive integer.
	 */
	private function id( array $args, string $name ): int {
		$v = isset( $args[0] ) ? (string) $args[0] : '';
		if ( ! ctype_digit( $v ) || (int) $v < 1 ) {
			/* translators: %s: argument name */
			throw new ApiError( 'invalid_param', sprintf( __( 'Invalid <%s>: a positive integer is required.', 'catalogrelay' ), $name ), 400 );
		}
		return (int) $v;
	}

	/**
	 * Common frame: format check, authorisation, error rendering, output, exit code.
	 *
	 * @param bool     $readonly Whether the command only reads.
	 * @param array    $assoc    Options.
	 * @param callable $body     Returns {row, exit}.
	 * @return void
	 */
	private function execute( bool $readonly, array $assoc, callable $body ): void {
		$format = isset( $assoc['format'] ) ? (string) $assoc['format'] : 'table';
		try {
			if ( ! in_array( $format, self::FORMATS, true ) ) {
				$format = 'table';
				throw new ApiError( 'invalid_format', __( 'Unknown --format; use table or json.', 'catalogrelay' ), 400 );
			}
			$this->authorize( $readonly );
			list( $row, $exit ) = $body();
		} catch ( CliExit $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			$body = ErrorFactory::body( $e );
			if ( 'internal_error' === $body['code'] ) {
				$this->io->err( get_class( $e ) . ': ' . $e->getMessage() ); // The shell is trusted: the cause, not only the generic message.
			}
			$this->fail( $body, $format );
			return;
		}
		if ( 'json' === $format ) {
			$this->io->out( (string) wp_json_encode( $row ) );
		} else {
			$this->io->table( $this->cells( $row ) );
		}
		if ( $exit > 0 ) {
			$this->io->halt( $exit );
		}
	}

	/**
	 * Capability and degraded-context checks.
	 *
	 * @param bool $readonly Read-only command.
	 * @return void
	 * @throws ApiError When refused.
	 */
	private function authorize( bool $readonly ): void {
		if ( ! $readonly && ! apply_filters( $this->d->prefix . 'core_cli_writes_allowed', true ) ) {
			throw new ApiError( 'writes_disabled', __( 'Write commands are disabled in this environment.', 'catalogrelay' ), 403 );
		}
		if ( get_current_user_id() > 0 && ! current_user_can( $this->d->capability ) ) {
			throw new ApiError( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'catalogrelay' ), 403 );
		}
	}

	/**
	 * Print a failure and exit non-zero (5 when a --wait gave up, else 1).
	 *
	 * @param array  $body   {code, message, data}.
	 * @param string $format Format.
	 * @return void
	 */
	private function fail( array $body, string $format ): void {
		$this->io->err( 'Error: ' . $body['message'] );
		if ( 'json' === $format ) {
			$this->io->out( (string) wp_json_encode( $body ) );
		}
		$this->io->halt( in_array( $body['code'], array( 'wait_timeout', 'wait_memory' ), true ) ? self::EXIT_WAIT_ABANDONED : 1 );
	}

	/**
	 * Table cells as strings.
	 *
	 * @param array $row Record.
	 * @return array
	 */
	private function cells( array $row ): array {
		$out = array();
		foreach ( $row as $k => $v ) {
			if ( is_bool( $v ) ) {
				$out[ $k ] = $v ? 'true' : 'false';
			} elseif ( null === $v ) {
				$out[ $k ] = '';
			} elseif ( is_scalar( $v ) ) {
				$out[ $k ] = (string) $v;
			} else {
				$out[ $k ] = (string) wp_json_encode( $v );
			}
		}
		return $out;
	}
}

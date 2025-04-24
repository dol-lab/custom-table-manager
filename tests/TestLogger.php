<?php

declare(strict_types=1);

namespace DolLab\CustomTableManager\Tests;

use Psr\Log\AbstractLogger;

class TestLogger extends AbstractLogger {

	public $records = array();

	public function log( $level, $message, array $context = array() ): void {
		$this->records[] = array(
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
	}

	public function hasInfoThatContains( string $search, array $context = array() ): bool {
		return $this->hasRecordThatPasses( 'info', $search, $context );
	}

	public function hasDebugThatContains( string $search, array $context = array() ): bool {
		return $this->hasRecordThatPasses( 'debug', $search, $context );
	}

	public function hasWarningThatContains( string $search, array $context = array() ): bool {
		return $this->hasRecordThatPasses( 'warning', $search, $context );
	}

	public function hasErrorThatContains( string $search, array $context = array() ): bool {
		return $this->hasRecordThatPasses( 'error', $search, $context );
	}

	private function hasRecordThatPasses( string $level, string $search, array $contextFilter = array() ): bool {
		foreach ( $this->records as $record ) {
			if ( $record['level'] !== $level ) {
				continue;
			}

			if ( strpos( $record['message'], $search ) === false ) {
				continue;
			}

			if ( ! empty( $contextFilter ) ) {
				$matches = true;
				foreach ( $contextFilter as $key => $value ) {
					if ( ! isset( $record['context'][ $key ] ) || $record['context'][ $key ] !== $value ) {
						$matches = false;
						break;
					}
				}
				if ( ! $matches ) {
					continue;
				}
			}

			return true;
		}

		return false;
	}
}

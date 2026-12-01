<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Github\Tests\Unit\AuditLog;

use OCA\Github\AuditLog\AuditLogger;
use OCA\Github\AuditLog\Operation;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase {

	public static function operations(): array {
		return array_map(static fn (Operation $o) => [$o], Operation::cases());
	}

	#[DataProvider('operations')]
	public function testOperationIsInTheFormTheServerAccepts(Operation $operation): void {
		// the pattern CriticalActionPerformedEvent checks on Nextcloud 36
		$this->assertMatchesRegularExpression('/^integration_github\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', $operation->value);
	}

	/**
	 * @param array<string, mixed> $parameters
	 */
	private function log(string $message, array $parameters): CriticalActionPerformedEvent {
		$events = [];
		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
			$events[] = $event;
		});

		(new AuditLogger($dispatcher))->log(Operation::AdminConfigUpdated, $message, $parameters);

		$this->assertCount(1, $events);
		$this->assertInstanceOf(CriticalActionPerformedEvent::class, $events[0]);
		return $events[0];
	}

	public function testDispatchesTheMessageAndParametersAndTheOperationWhereSupported(): void {
		$event = $this->log('GitHub admin setting %s was changed', ['config_key' => 'client_id']);

		$this->assertSame('GitHub admin setting client_id was changed', $event->getLogMessage());
		$this->assertSame(['config_key' => 'client_id'], $event->getParameters());
		$this->assertFalse($event->getObfuscateParameters());
		if (method_exists($event, 'getOperation')) {
			$this->assertSame('integration_github.admin_config.updated', $event->getOperation());
		}
	}

	public function testValuesDoNotChangeTheEntry(): void {
		$parameters = ['config_key' => '{operation}{params}', 'config_value' => '100%s'];

		$event = $this->log('GitHub admin setting %s was changed to %s', $parameters);

		// the logger replaces {placeholders} in the message, and admin_audit runs vsprintf() on it with the parameters
		$this->assertSame('GitHub admin setting (operation)(params) was changed to 100%%s', $event->getLogMessage());
		$this->assertSame('GitHub admin setting (operation)(params) was changed to 100%s', vsprintf($event->getLogMessage(), array_values($parameters)));
		$this->assertSame($parameters, $event->getParameters());
	}
}

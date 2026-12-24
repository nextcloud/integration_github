<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Github\Tests\Unit\Dashboard;

use Exception;
use OCA\Github\Dashboard\GithubWidget;
use OCA\Github\Service\GithubAPIService;
use OCA\Github\Service\SecretService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class GithubWidgetTest extends TestCase {

	/**
	 * @return array<string, array{array<string, string>, bool, string}> stored values, whether OAuth is possible, client ID for the browser
	 */
	public static function provideStoredOAuthApps(): array {
		return [
			'an OAuth app' => [['client_id' => 'encrypted my-id', 'client_secret' => 'encrypted my-secret'], true, 'my-id'],
			'an ID that cannot be decrypted' => [['client_id' => 'broken', 'client_secret' => 'encrypted my-secret'], false, ''],
			'a secret that cannot be decrypted' => [['client_id' => 'encrypted my-id', 'client_secret' => 'broken'], false, 'my-id'],
			'no OAuth app' => [[], false, ''],
		];
	}

	/**
	 * @param array<string, string> $storedValues
	 */
	#[DataProvider('provideStoredOAuthApps')]
	public function testLoadGivesTheBrowserTheDecryptedClientId(array $storedValues, bool $oauthIsPossible, string $clientId): void {
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $storedValues[$key] ?? $default
		);
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnCallback(
			static fn (string $value): string => str_starts_with($value, 'encrypted ') ? substr($value, 10) : throw new Exception('HMAC does not match')
		);
		$secretService = new SecretService(
			$this->createMock(IConfig::class), $appConfig, $this->createMock(IUserManager::class), $crypto, $this->createMock(LoggerInterface::class)
		);
		$initialState = $this->createMock(IInitialState::class);
		$initialState->expects($this->once())
			->method('provideInitialState')
			->with('user-config', ['oauth_is_possible' => $oauthIsPossible, 'client_id' => $clientId, 'use_popup' => false]);

		$widget = new GithubWidget(
			$this->createMock(IL10N::class), $appConfig, $this->createMock(IURLGenerator::class), $initialState,
			$this->createMock(GithubAPIService::class), $secretService, 'alice'
		);
		$widget->load();
	}
}

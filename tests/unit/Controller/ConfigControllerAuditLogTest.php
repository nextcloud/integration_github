<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Github\Tests\Unit\Controller;

use OCA\Github\AppInfo\Application;
use OCA\Github\AuditLog\AuditLogger;
use OCA\Github\AuditLog\Operation;
use OCA\Github\Controller\ConfigController;
use OCA\Github\Reference\GithubIssuePrReferenceProvider;
use OCA\Github\Service\GithubAPIService;
use OCA\Github\Service\SecretService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Drives ConfigController with the requests the settings pages send and checks
 * every entry it writes to the audit log.
 */
class ConfigControllerAuditLogTest extends TestCase {
	private const PERSONAL_TOKEN = 'ghp_personal_token';
	private const OAUTH_TOKEN = 'gho_oauth_token';
	private const CLIENT_ID = 'Iv1.client_id';
	private const CLIENT_SECRET = 'client_secret_value';
	private const DEFAULT_TOKEN = 'ghp_default_token';

	/** @var array<string, string> */
	private array $userValues = [];
	/** @var array<string, string> */
	private array $appValues = [];
	/** @var list<array{Operation, string, array<string, mixed>, string, array<string, string>}> operation, message, parameters, the message as admin_audit writes it, the user values at that moment */
	private array $entries = [];
	private int $revokeCalls = 0;
	/** @var array<string, array<string, mixed>> GitHub /user response by token */
	private array $githubUsers = [
		self::PERSONAL_TOKEN => ['login' => 'alice-gh', 'id' => 42, 'name' => 'Alice'],
		self::OAUTH_TOKEN => ['login' => 'alice-gh', 'id' => 42, 'name' => 'Alice'],
	];

	private function createController(): ConfigController {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(fn ($u, $a, $k, $d = '') => $this->userValues[$k] ?? $d);
		$config->method('setUserValue')->willReturnCallback(function ($u, $a, $k, $v): void {
			$this->userValues[$k] = (string)$v;
		});
		$config->method('deleteUserValue')->willReturnCallback(function ($u, $a, $k): void {
			unset($this->userValues[$k]);
		});

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(fn ($k, $d = '', $lazy = false) => $this->appValues[$k] ?? $d);
		$appConfig->method('setAppValueString')->willReturnCallback(function ($k, $v, $lazy = false, $sensitive = false): bool {
			$changed = ($this->appValues[$k] ?? '') !== $v;
			$this->appValues[$k] = $v;
			return $changed;
		});

		// ICrypto::encrypt() uses a random IV, so the same value never encrypts to the same string twice
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('encrypt')->willReturnCallback(fn (string $v) => 'enc:' . bin2hex(random_bytes(4)) . ':' . base64_encode($v));
		$crypto->method('decrypt')->willReturnCallback(fn (string $v) => base64_decode(explode(':', $v, 3)[2]));
		$secretService = new SecretService($config, $appConfig, $this->createMock(IUserManager::class), $crypto, $this->createMock(LoggerInterface::class));

		$githubAPIService = $this->createMock(GithubAPIService::class);
		$githubAPIService->method('request')->willReturnCallback(
			fn (?string $userId, string $endPoint) => $this->githubUsers[$secretService->getEncryptedUserValue($userId, 'token')] ?? ['error' => 'Bad credentials'],
		);
		$githubAPIService->method('revokeOauthToken')->willReturnCallback(function (): array {
			$this->revokeCalls++;
			return [];
		});
		$githubAPIService->method('requestOAuthAccessToken')->willReturn(['access_token' => self::OAUTH_TOKEN]);
		$githubAPIService->method('updateLinkTokenUserInfo')->willReturn(['user_name' => 'bot', 'user_displayname' => 'Bot']);

		$auditLogger = $this->createMock(AuditLogger::class);
		$auditLogger->method('log')->willReturnCallback(function (Operation $operation, string $message, array $parameters = []): void {
			// the real AuditLogger formats the message, and admin_audit runs vsprintf() on it with the parameters
			$events = [];
			$dispatcher = $this->createMock(IEventDispatcher::class);
			$dispatcher->method('dispatchTyped')->willReturnCallback(function (Event $event) use (&$events): void {
				$events[] = $event;
			});
			(new AuditLogger($dispatcher))->log($operation, $message, $parameters);
			$written = vsprintf($events[0]->getLogMessage(), array_values($events[0]->getParameters()));
			$this->entries[] = [$operation, $message, $parameters, $written, $this->userValues];
		});

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')->willReturn('/route');
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ConfigController(
			Application::APP_ID,
			$this->createMock(IRequest::class),
			$config,
			$appConfig,
			$urlGenerator,
			$l10n,
			$this->createMock(IInitialState::class),
			$this->createMock(LoggerInterface::class),
			$githubAPIService,
			$secretService,
			$this->createMock(GithubIssuePrReferenceProvider::class),
			$auditLogger,
			'alice',
		);
	}

	/** @return list<Operation> */
	private function operations(): array {
		return array_map(static fn (array $entry) => $entry[0], $this->entries);
	}

	/** @return list<array{Operation, array<string, mixed>}> */
	private function operationsAndParameters(): array {
		return array_map(static fn (array $entry) => [$entry[0], $entry[2]], $this->entries);
	}

	private function connectWithPersonalToken(): void {
		// PersonalSettings.vue connectWithToken()
		$this->createController()->setConfig(['token' => self::PERSONAL_TOKEN]);
	}

	private function connectWithOauth(): void {
		$this->appValues['client_id'] = 'enc:0:' . base64_encode(self::CLIENT_ID);
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);
		// utils.js oauthConnect(), then GitHub redirects back
		$this->createController()->setConfig(['oauth_state' => 'state', 'redirect_uri' => 'https://cloud.example/apps/integration_github/oauth-redirect', 'oauth_origin' => 'settings']);
		$this->createController()->oauthRedirect('code', 'state');
	}

	public function testPersonalTokenConnectWritesOneConnectedEntryForAPersonalToken(): void {
		$this->connectWithPersonalToken();

		$this->assertSame([[Operation::AccountConnected, ['github_user' => 'alice-gh', 'token_type' => 'personal']]], $this->operationsAndParameters());
		$this->assertSame('User connected the GitHub account alice-gh with a personal access token', $this->entries[0][3]);
		// written after the connection is stored
		$this->assertSame('personal', $this->entries[0][4]['token_type'] ?? null);
	}

	public function testInvalidPersonalTokenWritesNoConnectedEntry(): void {
		$this->createController()->setConfig(['token' => 'ghp_revoked']);

		$this->assertSame([], $this->operations());
	}

	public function testOauthConnectWritesOneConnectedEntryForAnOauthToken(): void {
		$this->connectWithOauth();

		$this->assertSame([[Operation::AccountConnected, ['github_user' => 'alice-gh', 'token_type' => 'oauth']]], $this->operationsAndParameters());
		$this->assertSame('User connected the GitHub account alice-gh with OAuth', $this->entries[0][3]);
		// written after the connection and the account name are stored
		$this->assertSame('alice-gh', $this->entries[0][4]['user_name'] ?? null);
	}

	public function testOauthConnectWhoseUserRequestFailsWritesNoEntry(): void {
		// GitHub answers the request for the account with an error
		$this->githubUsers = [];
		$this->connectWithOauth();

		$this->assertSame([], $this->operations());
	}

	public function testOauthRedirectWithAWrongStateWritesNoEntry(): void {
		$this->appValues['client_id'] = 'enc:0:' . base64_encode(self::CLIENT_ID);
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);
		$this->userValues['oauth_state'] = 'state';
		$this->createController()->oauthRedirect('code', 'forged');

		$this->assertSame([], $this->operations());
	}

	public static function connectedUsers(): array {
		return [
			'personal token' => ['connectWithPersonalToken', 'personal'],
			'OAuth' => ['connectWithOauth', 'oauth'],
		];
	}

	#[DataProvider('connectedUsers')]
	public function testDisconnectWritesOneDisconnectedEntry(string $connect, string $tokenType): void {
		$this->$connect();
		$this->entries = [];

		// PersonalSettings.vue onLogoutClick()
		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['github_user' => 'alice-gh', 'token_type' => $tokenType]]], $this->operationsAndParameters());
		$this->assertSame('User disconnected the GitHub account alice-gh', $this->entries[0][3]);
		// written after the connection is removed
		$this->assertArrayNotHasKey('user_name', $this->entries[0][4]);
		// only an OAuth token is revoked at GitHub
		$this->assertSame($tokenType === 'oauth' ? 1 : 0, $this->revokeCalls);
	}

	public function testDisconnectOfAConnectionWithoutTokenTypeWritesOneEntry(): void {
		// token_type is stored since 1.0.4, older connections only have a token and an account name
		$this->connectWithPersonalToken();
		unset($this->userValues['token_type']);
		$this->entries = [];

		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([[Operation::AccountDisconnected, ['github_user' => 'alice-gh', 'token_type' => '']]], $this->operationsAndParameters());
	}

	public function testDisconnectWhileNotConnectedWritesNoEntry(): void {
		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([], $this->operations());
	}

	public function testDisconnectWithALeftoverTokenTypeButNoAccountWritesNoEntry(): void {
		$this->userValues['token_type'] = 'personal';

		$this->createController()->setConfig(['token' => '']);

		$this->assertSame([], $this->operations());
	}

	public function testUserPreferencesWriteNoEntry(): void {
		$this->createController()->setConfig(['search_issues_enabled' => '1', 'navigation_enabled' => '0']);

		$this->assertSame([], $this->operations());
	}

	public function testAdminSwitchWritesOneEntryWithItsValue(): void {
		// AdminSettings.vue onCheckboxChanged()
		$this->createController()->setAdminConfig(['allow_default_link_token_to_guests' => '1']);

		$this->assertSame([Operation::AdminConfigUpdated], $this->operations());
		$this->assertSame(['config_key' => 'allow_default_link_token_to_guests', 'config_value' => '1'], $this->entries[0][2]);
		$this->assertSame('GitHub admin setting allow_default_link_token_to_guests was changed to 1', $this->entries[0][3]);
	}

	public function testAdminSwitchThatDidNotChangeWritesNoEntry(): void {
		$this->appValues['use_popup'] = '1';
		$this->createController()->setAdminConfig(['use_popup' => '1']);

		$this->assertSame([], $this->operations());
	}

	public function testSensitiveAdminConfigWritesAnEntryOnlyForTheValuesThatChanged(): void {
		$this->appValues['client_id'] = 'enc:0:' . base64_encode(self::CLIENT_ID);
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);
		$this->appValues['default_link_token'] = 'enc:0:' . base64_encode(self::DEFAULT_TOKEN);

		// AdminSettings.vue onInput() after a reload: client_id is always sent, the dummy secret and token are not
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'default_link_token' => 'ghp_new_default_token']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'default_link_token']]], $this->operationsAndParameters());
		$this->assertSame('GitHub admin setting default_link_token was changed', $this->entries[0][3]);
	}

	public function testClearingASecretWritesOneEntry(): void {
		$this->appValues['client_secret'] = 'enc:0:' . base64_encode(self::CLIENT_SECRET);

		$this->createController()->setSensitiveAdminConfig(['client_secret' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_secret']]], $this->operationsAndParameters());
	}

	public function testSensitiveAdminConfigOnAFreshInstallWritesOnlyTheTypedValue(): void {
		// AdminSettings.vue onInput() on a fresh install sends the empty secret and token along with the client ID
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => '', 'default_link_token' => '']);

		$this->assertSame([[Operation::AdminConfigUpdated, ['config_key' => 'client_id']]], array_map(static fn (array $e) => [$e[0], $e[2]], $this->entries));
	}

	public function testNoSecretReachesTheAuditLog(): void {
		$this->connectWithPersonalToken();
		$this->createController()->setConfig(['token' => '']);
		$this->connectWithOauth();
		$this->createController()->setConfig(['token' => '']);
		$this->createController()->setSensitiveAdminConfig(['client_id' => self::CLIENT_ID, 'client_secret' => 'client_secret_new', 'default_link_token' => 'ghp_default_new']);

		$this->assertNotEmpty($this->entries);
		$written = json_encode(array_map(static fn (array $e) => [$e[2], $e[3]], $this->entries));
		// the client ID is not a secret, but the README says that only the name of that setting is written
		foreach ([self::PERSONAL_TOKEN, self::OAUTH_TOKEN, self::CLIENT_ID, self::CLIENT_SECRET, 'client_secret_new', 'ghp_default_new'] as $secret) {
			$this->assertStringNotContainsString($secret, $written);
		}
	}
}

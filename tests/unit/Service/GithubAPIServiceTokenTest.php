<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Github\Tests\Unit\Service;

use Exception;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use OCA\Github\Service\GithubAPIService;
use OCA\Github\Service\SecretService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Notification\IManager;
use OCP\Security\ICrypto;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Which token the requests to GitHub are sent with
 */
class GithubAPIServiceTokenTest extends TestCase {
	private const DEFAULT = 'the default token';

	/** @var array<string, string> the token of each user */
	private const USER_TOKENS = ['connected' => 'the token of the user', 'connected guest' => 'the token of the guest'];

	/** @var list<?string> the Authorization header of each request */
	private array $sent = [];
	/** @var list<string> the address of each request */
	private array $urls = [];
	/** @var list<array{string, array}> message and context of each log entry */
	private array $logged = [];

	/**
	 * @param array<string, string> $appValues
	 * @param string|Exception $answer what GitHub answers to each request
	 */
	private function service(array $appValues, string|Exception $answer = '[]'): GithubAPIService {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (string $userId, string $appName, string $key, mixed $default = ''): mixed => $key === 'token' ? (self::USER_TOKENS[$userId] ?? '') : $default
		);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnCallback(
			static fn (string $key, string $default = ''): string => $appValues[$key] ?? $default
		);
		$userManager = $this->createMock(IUserManager::class);
		$userManager->method('get')->willReturnCallback(function (string $userId): IUser {
			$user = $this->createMock(IUser::class);
			$user->method('getBackendClassName')->willReturn(str_contains($userId, 'guest') ? 'Guests' : 'Database');
			return $user;
		});
		$crypto = $this->createMock(ICrypto::class);
		$crypto->method('decrypt')->willReturnArgument(0);
		$logger = $this->createMock(LoggerInterface::class);
		foreach (['debug', 'warning'] as $level) {
			$logger->method($level)->willReturnCallback(function (string $message, array $context = []): void {
				$this->logged[] = [$message, $context];
			});
		}

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(is_string($answer) ? $answer : '');
		$client = $this->createMock(IClient::class);
		$send = function (string $url, array $options = []) use ($response, $answer): IResponse {
			$this->sent[] = $options['headers']['Authorization'] ?? null;
			$this->urls[] = $url;
			return $answer instanceof Exception ? throw $answer : $response;
		};
		foreach (['get', 'post', 'delete'] as $method) {
			$client->method($method)->willReturnCallback($send);
		}
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($client);

		return new GithubAPIService(
			new SecretService($config, $appConfig, $userManager, $crypto, $logger),
			$logger,
			$this->createMock(IL10N::class),
			$config,
			$appConfig,
			$this->createMock(IURLGenerator::class),
			$userManager,
			$this->createMock(IManager::class),
			$clientService,
		);
	}

	public static function previewTokens(): array {
		$forGuests = ['allow_default_link_token_to_guests' => '1'];
		$forAnonymous = ['allow_default_link_token_to_anonymous' => '1'];
		return [
			'user without a token' => ['somebody', [], 'token ' . self::DEFAULT],
			'user with a token' => ['connected', [], 'token the token of the user'],
			'guest' => ['guest', [], null],
			'guest, allowed' => ['guest', $forGuests, 'token ' . self::DEFAULT],
			'guest, only anonymous users are allowed' => ['guest', $forAnonymous, null],
			'guest with a token' => ['connected guest', [], 'token the token of the guest'],
			'anonymous user' => [null, [], null],
			'anonymous user, allowed' => [null, $forAnonymous, 'token ' . self::DEFAULT],
			'anonymous user, only guests are allowed' => [null, $forGuests, null],
		];
	}

	/**
	 * @param array<string, string> $settings
	 */
	#[DataProvider('previewTokens')]
	public function testLinkPreviewsUseTheDefaultToken(?string $userId, array $settings, ?string $expected): void {
		$service = $this->service(['default_link_token' => self::DEFAULT] + $settings);

		$service->getIssueInfo($userId, 'nextcloud', 'server', 1);
		$service->getPrInfo($userId, 'nextcloud', 'server', 1);
		$service->getIssueCommentInfo($userId, 'nextcloud', 'server', 1);
		$service->getIssueReactionsInfo($userId, 'nextcloud', 'server', 1);
		$service->getIssueCommentReactionsInfo($userId, 'nextcloud', 'server', 1);
		$service->getFileContent($userId, 'nextcloud', 'server', 'main', 'README.md');
		$service->getCommitInfo($userId, 'nextcloud', 'server', 'main');
		$service->getUserInfo($userId, 'somebody');
		$service->getContextualUserInfo($userId, 'somebody', 'issue', 1);

		$this->assertSame(array_fill(0, 9, $expected), $this->sent);
	}

	public function testLinkPreviewsWorkWithoutAnyToken(): void {
		$service = $this->service([]);

		$this->assertSame([], $service->getIssueInfo('somebody', 'nextcloud', 'server', 1));
		$this->assertSame([null], $this->sent);
	}

	public function testAvatarsUseTheDefaultTokenOnlyToFindTheImage(): void {
		$service = $this->service(['default_link_token' => self::DEFAULT], '{"avatar_url": "https://avatars.example.org/1"}');

		$this->assertNotNull($service->getAvatar('somebody', 'octocat'));
		$this->assertSame(['token ' . self::DEFAULT, null], $this->sent);
	}

	public function testNotificationsNeverUseTheDefaultToken(): void {
		$service = $this->service(['default_link_token' => self::DEFAULT]);

		$service->getNotifications('somebody');
		$service->getNotifications('connected');

		$this->assertSame([null, 'token the token of the user'], $this->sent);
	}

	public function testANewDefaultTokenIsCheckedInsteadOfTheStoredOne(): void {
		$service = $this->service(['default_link_token' => 'the old token', 'allow_default_link_token_to_anonymous' => '1']);

		$service->updateLinkTokenUserInfo('the new token');

		$this->assertSame(['token the new token'], $this->sent);
	}

	public function testNothingIsAskedWhenTheDefaultTokenIsRemoved(): void {
		$service = $this->service([]);

		$this->assertSame(['user_name' => '', 'user_displayname' => ''], $service->updateLinkTokenUserInfo(''));
		$this->assertSame([], $this->sent);
	}

	public static function namesThatLeadElsewhere(): array {
		return [
			'issue' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '..', 'user', 1)],
			'issue, owner only' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '..#', 'server', 1)],
			'issue, encoded' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '%2E%2e', 'user', 1)],
			'issue, first dot encoded' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '%2e.', 'user', 1)],
			'issue, second dot encoded' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '.%2e', 'user', 1)],
			'issue, with a parameter' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '..;', 'user', 1)],
			'issue, with an encoded parameter' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, '..%3B', 'user', 1)],
			'issue, cut off' => [static fn (GithubAPIService $s, string $user) => $s->getIssueInfo($user, 'nextcloud', 'server#', 1)],
			'pull request' => [static fn (GithubAPIService $s, string $user) => $s->getPrInfo($user, '..', 'user', 1)],
			'pull request, cut off' => [static fn (GithubAPIService $s, string $user) => $s->getPrInfo($user, 'nextcloud', 'server?', 1)],
			'comment' => [static fn (GithubAPIService $s, string $user) => $s->getIssueCommentInfo($user, 'nextcloud', '..', 1)],
			'commit' => [static fn (GithubAPIService $s, string $user) => $s->getCommitInfo($user, 'o', 'r', 'main/../../../../user/repos')],
			'file' => [static fn (GithubAPIService $s, string $user) => $s->getFileContent($user, 'o', 'r', 'main', '../../../../user/repos')],
			'user' => [static fn (GithubAPIService $s, string $user) => $s->getUserInfo($user, '..')],
		];
	}

	#[DataProvider('namesThatLeadElsewhere')]
	public function testALinkCannotLeadToAnotherEndpoint(callable $ask): void {
		$service = $this->service(['default_link_token' => self::DEFAULT]);

		foreach (['somebody', 'connected'] as $user) {
			// the previews show the message of the body
			$this->assertSame(['error' => 'Not Found', 'status' => 404, 'body' => ['message' => 'Not Found']], $ask($service, $user));
		}
		$this->assertSame([], $this->sent);
	}

	public function testNamesWithDotsAreAllowed(): void {
		$service = $this->service(['default_link_token' => self::DEFAULT]);

		$service->getIssueInfo('somebody', 'nextcloud', '.github', 1);
		$service->getIssueInfo('somebody', 'nextcloud', 'nextcloud.com', 1);
		$service->getUserInfo('somebody', 'dependabot[bot]');
		$service->getCommitInfo('somebody', 'nextcloud', 'server', 'feat/a+b@2');
		foreach (['.github/a..b/.../...md', '..a/.-b/_c', '@nextcloud/(group)/[id].vue', 'my%20file;%23.txt', '.%5Bid%5D.vue', '.[id]/.@x/.étoile', './README.md', 'dir/héllo,=&!$\'~*:.md'] as $file) {
			$service->getFileContent('somebody', 'nextcloud', 'server', 'v1..2', $file);
		}

		$this->assertCount(12, $this->sent);
	}

	public function testTheCommitOfABranchIsAskedForWithoutAllItsFiles(): void {
		$this->service([])->getCommitInfo('somebody', 'nextcloud', 'server', 'feat/login');

		$this->assertSame(['https://api.github.com/repos/nextcloud/server/commits/feat/login?per_page=1'], $this->urls);
	}

	public static function requestsWithASecret(): array {
		return [
			'preview' => [static fn (GithubAPIService $s) => $s->getIssueInfo('somebody', 'nextcloud', 'server', 1)],
			'revoked token' => [static fn (GithubAPIService $s) => $s->revokeOauthToken('connected')],
			'new token' => [static fn (GithubAPIService $s) => $s->requestOAuthAccessToken(['client_secret' => 'secret'], 'POST')],
		];
	}

	#[DataProvider('requestsWithASecret')]
	public function testTheLogGetsNoTraceOfAFailedRequest(callable $ask): void {
		// the trace of an exception contains the arguments of the calls, with the headers of the request
		$request = new Request('GET', 'https://api.github.com/');
		foreach ([new ConnectException('timeout', $request), new ClientException('refused', $request, new Response(403)), new ClientException('missing', $request, new Response(404))] as $error) {
			$this->logged = [];
			$ask($this->service(['default_link_token' => self::DEFAULT], $error));

			$this->assertCount(1, $this->logged);
			[$message, $context] = $this->logged[0];
			$this->assertStringContainsString($error->getMessage(), $message);
			$this->assertArrayNotHasKey('exception', $context);
		}
	}
}

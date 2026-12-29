<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Github\Tests\Unit\Reference;

use OC\Collaboration\Reference\ReferenceManager;
use OCA\Github\Reference\GithubCodeReferenceProvider;
use OCA\Github\Service\GithubAPIService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which branch and which file a code link is resolved to
 */
class GithubCodeReferenceProviderTest extends TestCase {
	private const NOT_FOUND = ['error' => 'Not Found', 'body' => ['message' => 'Not Found']];

	/**
	 * @param list<string> $branches the branches of the repository
	 * @param list<string> $files the files on each of them, and on the default branch
	 * @return array the rich object of the preview
	 */
	private function preview(string $link, array $branches, array $files): array {
		$service = $this->createMock(GithubAPIService::class);
		$service->method('getCommitInfo')->willReturnCallback(
			static fn (?string $userId, string $owner, string $repo, string $ref): array => match (true) {
				in_array($ref, $branches, true) => ['sha' => 'abc', 'commit' => ['message' => 'a change'], 'files' => ['a file']],
				// GitHub answers with the status of the branch and with its comments
				in_array($ref, array_map(static fn (string $branch): string => $branch . '/status', $branches), true) => ['state' => 'pending', 'sha' => 'abc'],
				in_array($ref, array_map(static fn (string $branch): string => $branch . '/comments', $branches), true) => [],
				default => self::NOT_FOUND,
			}
		);
		$service->method('getFileContent')->willReturnCallback(
			static fn (?string $userId, string $owner, string $repo, string $ref, string $filePath): array => in_array($filePath, $files, true)
				? ['type' => 'file', 'html_url' => 'the page of the file', 'content' => base64_encode("$ref: $filePath\nsecond line")]
				: self::NOT_FOUND
		);
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnArgument(3);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getAppValueString')->willReturnArgument(1);
		$provider = new GithubCodeReferenceProvider(
			$service,
			$config,
			$appConfig,
			$this->createMock(IL10N::class),
			$this->createMock(IURLGenerator::class),
			$this->createMock(ReferenceManager::class),
			'somebody',
		);

		return $provider->resolveReference($link)?->getRichObject() ?? [];
	}

	public static function links(): array {
		return [
			'usual path' => ['main', 'lib/base.php'],
			'name of the branch as a folder' => ['main', 'src/main/java/App.java'],
			'name of the branch as the first folder' => ['main', 'main/main/App.java'],
			'name of the branch at the end of a folder' => ['main', 'docs/domain/index.md'],
			'branch with a slash' => ['feature/login', 'src/feature/login/form.js'],
			'branch with a slash and the folder status' => ['feature/login', 'status/index.js'],
			'branch with a slash and the folder comments' => ['feature/login', 'comments/index.js'],
			'commit' => ['691cbe485e1323759037b7d9256e4fc1ab2de865', 'src/main.js'],
		];
	}

	#[DataProvider('links')]
	public function testTheFileOfTheLinkIsShown(string $branch, string $file): void {
		$preview = $this->preview("https://github.com/owner/repo/blob/$branch/$file#L1", [$branch], [$file]);

		$this->assertSame('code', $preview['github_type']);
		// nothing else of the commit, it can be big
		$this->assertSame(['original_ref' => $branch, 'sha' => 'abc'], $preview['ref']);
		$this->assertSame($file, $preview['filePath']);
		$this->assertSame(["$branch: $file"], $preview['lines']);
	}

	public function testNoOtherFileIsShownForAnUnknownBranch(): void {
		$preview = $this->preview('https://github.com/owner/repo/blob/docs/README.md#L1', ['main'], ['README.md', 'docs/README.md']);

		$this->assertSame('code-error', $preview['github_type']);
		$this->assertSame('Not Found', $preview['error']);
	}
}

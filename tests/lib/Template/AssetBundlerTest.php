<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Template;

use OC\Files\AppData\AppData;
use OC\Files\AppData\Factory;
use OC\Template\AssetBundler;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class AssetBundlerTest extends TestCase {
	private AppData&MockObject $appData;
	private IConfig&MockObject $config;
	private LoggerInterface&MockObject $logger;
	private AssetBundler $bundler;
	private string $dir;
	/** @var array<string, string> name => content of the generated files */
	private array $files = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->dir = rtrim(Server::get(ITempManager::class)->getTemporaryFolder(), '/');

		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('fileExists')->willReturnCallback(fn (string $name): bool => isset($this->files[$name]));
		$folder->method('newFile')->willReturnCallback(function (string $name, string $content): ISimpleFile {
			$this->files[$name] = $content;
			return $this->createMock(ISimpleFile::class);
		});
		$folder->method('getFile')->willReturnCallback(function (string $name): ISimpleFile {
			if (!isset($this->files[$name])) {
				throw new NotFoundException();
			}
			$file = $this->createMock(ISimpleFile::class);
			$file->method('getContent')->willReturn($this->files[$name]);
			$file->method('getSize')->willReturn(strlen($this->files[$name]));
			$file->method('putContent')->willReturnCallback(function (string $content) use ($name): void {
				$this->files[$name] = $content;
			});
			return $file;
		});
		$this->appData = $this->createMock(AppData::class);
		$this->appData->method('getFolder')->willReturnCallback(fn (): ISimpleFolder => $folder);
		$factory = $this->createMock(Factory::class);
		$factory->method('get')->willReturn($this->appData);

		$urlGenerator = $this->createMock(IURLGenerator::class);
		$urlGenerator->method('linkToRoute')
			->willReturnCallback(fn (string $route, array $args): string => '/bundled/' . $args['fileName']);
		$cacheFactory = $this->createMock(ICacheFactory::class);
		$cacheFactory->method('createDistributed')->willReturn($this->createMock(ICache::class));
		$this->config = $this->createMock(IConfig::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->bundler = new AssetBundler($factory, $urlGenerator, $this->config, $this->logger, $cacheFactory);
	}

	/**
	 * @return array{path: string, url: string}
	 */
	private function asset(string $file, string $content): array {
		$path = $this->dir . '/' . $file;
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), recursive: true);
		}
		file_put_contents($path, $content);
		return ['path' => $path, 'url' => '/' . $file . '?v=1'];
	}

	private function bundled(string $url): string {
		$this->assertStringStartsWith('/bundled/', $url);
		$name = substr($url, strlen('/bundled/'));
		$this->assertSame($this->files[$name], gzdecode($this->files[$name . '.gzip']));
		return $this->files[$name];
	}

	public function testBundlesStylesheetsInOrder(): void {
		$urls = $this->bundler->bundleStylesheets([
			$this->asset('a/css/a.css', '@charset "utf-8";.a{color:red}'),
			$this->asset('b/css/b.css', '.b{color:blue}'),
		]);

		$this->assertCount(1, $urls);
		$this->assertSame(".a{color:red}\n.b{color:blue}\n", $this->bundled($urls[0]));
	}

	public function testInlinesImportsAndRebasesUrls(): void {
		$this->asset('app/css/chunks/c.css', '.c{background:url(../../img/c.svg)}');
		$urls = $this->bundler->bundleStylesheets([
			$this->asset('app/css/a.css', "/* entry */\n@import './chunks/c.css';\n@import url(\"chunks/c.css?v=2\");.a{background:url('a.svg')}"),
			$this->asset('b/b.css', '.b{background:url(data:image/png;base64,AA==);mask:url("#m");src:url(/x.woff);content:"url(b.svg)"}/* url(b.svg) */'),
		]);

		$this->assertCount(1, $urls);
		$this->assertSame(
			".c{background:url(/app/css/chunks/../../img/c.svg)}\n"
			. ".a{background:url('/app/css/a.svg')}\n"
			. '.b{background:url(data:image/png;base64,AA==);mask:url("#m");src:url(/x.woff);content:"url(b.svg)"}/* url(b.svg) */' . "\n",
			$this->bundled($urls[0]),
		);
	}

	public function testKeepsLastOccurrenceOfRepeatedImport(): void {
		$this->asset('c.css', '.c{}');
		$urls = $this->bundler->bundleStylesheets([
			$this->asset('a.css', '@import "c.css";.a{}'),
			$this->asset('b.css', '@import "c.css";.b{}'),
		]);

		$this->assertSame(".a{}\n.c{}\n.b{}\n", $this->bundled($urls[0]));
	}

	public function testKeepsRepeatedImportsWithLayers(): void {
		$this->asset('c.css', '@layer c{.c{}}');
		$urls = $this->bundler->bundleStylesheets([
			$this->asset('a.css', '@import "c.css";.a{}'),
			$this->asset('b.css', '@import "c.css";.b{}'),
		]);

		$this->assertSame("@layer c{.c{}}\n.a{}\n@layer c{.c{}}\n.b{}\n", $this->bundled($urls[0]));
	}

	public static function dataNotBundleable(): array {
		return [
			'unclosed block' => ['.x{color:red'],
			'unclosed comment' => ['.x{} /* foo'],
			'unclosed string' => ['.x{content:"foo}'],
			'dangling selector' => ['.x{} .y'],
			'external import' => ['@import "https://example.com/x.css";.x{}'],
			'conditional import' => ['@import "a.css" screen;.x{}'],
			'missing import' => ['@import "missing.css";.x{}'],
			'circular import' => ['@import "x.css";.x{}'],
			'import of another file type' => ['@import "a.txt";.x{}'],
			'namespace' => ['@namespace svg url(http://www.w3.org/2000/svg);.x{}'],
			'relative image-set' => ['.x{background:image-set("x.png" 1x)}'],
		];
	}

	#[DataProvider('dataNotBundleable')]
	public function testKeepsPositionOfStylesheetsThatCannotBeBundled(string $css): void {
		$this->asset('a.txt', '.txt{}');
		$urls = $this->bundler->bundleStylesheets([
			$this->asset('a.css', '.a{}'),
			$this->asset('b.css', '.b{}'),
			$this->asset('x.css', $css),
			$this->asset('c.css', '.c{}'),
		]);

		$this->assertCount(3, $urls);
		$this->assertSame(".a{}\n.b{}\n", $this->bundled($urls[0]));
		$this->assertSame(['/x.css?v=1', '/c.css?v=1'], array_slice($urls, 1));
	}

	public function testReusesBundleUntilAFileChanges(): void {
		$assets = [$this->asset('a.css', '.a{}'), $this->asset('b.css', '.b{}')];
		$first = $this->bundler->bundleStylesheets($assets);
		$count = count($this->files);

		$this->assertSame($first, $this->bundler->bundleStylesheets($assets));
		$this->assertCount($count, $this->files);

		clearstatcache();
		$changed = $this->bundler->bundleStylesheets([$assets[0], $this->asset('b.css', '.b{color:red}')]);
		clearstatcache();
		$this->assertNotSame($first, $changed);
	}

	public function testFallsBackWhenAppDataIsNotWritable(): void {
		$appData = $this->createMock(AppData::class);
		$appData->method('getFolder')->willThrowException(new NotFoundException());
		$appData->method('newFolder')->willThrowException(new NotPermittedException());
		$factory = $this->createMock(Factory::class);
		$factory->method('get')->willReturn($appData);
		$this->logger->expects($this->once())->method('warning');
		$bundler = new AssetBundler($factory, $this->createMock(IURLGenerator::class), $this->config, $this->logger, $this->createMock(ICacheFactory::class));

		$this->assertSame(['/a.css?v=1', '/b.css?v=1'], $bundler->bundleStylesheets([
			$this->asset('a.css', '.a{}'),
			$this->asset('b.css', '.b{}'),
		]));
	}

	public function testBundlesOnlyGeneratedTranslations(): void {
		$a = "OC.L10N.register(\n    \"a\",\n    {\n    \"Hi\" : \"Hallo (a);\"\n},\n\"nplurals=2; plural=(n != 1);\");\n";
		$b = 'OC.L10N.register("b", {"x": ["y", "z",],}, "");';
		$urls = $this->bundler->bundleTranslations([
			$this->asset('a/l10n/de.js', $a),
			$this->asset('broken/l10n/de.js', 'OC.L10N.register("broken", {"x": "y}, "");'),
			$this->asset('code/l10n/de.js', 'OC.L10N.register("code", {}, "");alert(1);'),
			$this->asset('b/l10n/de.js', $b),
		]);

		$this->assertSame(['/broken/l10n/de.js?v=1', '/code/l10n/de.js?v=1'], array_slice($urls, 1));
		$this->assertSame(trim($a) . "\n" . $b . "\n", $this->bundled($urls[0]));
	}

	public static function dataIsEnabled(): array {
		return [
			[true, false, true, true],
			[false, false, true, false],
			[true, true, true, false],
			[true, false, false, false],
		];
	}

	#[DataProvider('dataIsEnabled')]
	public function testIsEnabled(bool $installed, bool $debug, bool $bundleAssets, bool $expected): void {
		$this->config->method('getSystemValueBool')->willReturnMap([
			['installed', false, $installed],
			['debug', false, $debug],
			['bundle_assets', true, $bundleAssets],
		]);

		$this->assertSame($expected, $this->bundler->isEnabled());
	}
}

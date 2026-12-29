<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Template;

use OC\Files\AppData\Factory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use Psr\Log\LoggerInterface;

/**
 * Combines the stylesheets and the translation scripts of a page, so that the
 * number of requests does not grow with every enabled app.
 *
 * Bundles are named after the files they consist of and are never modified.
 * Files that cannot be combined safely keep their own URL and their position.
 *
 * @psalm-type Asset = array{path: string, url: string}
 */
class AssetBundler {
	/** Folder in the css and js app data, also part of the bundle URLs */
	private const FOLDER = 'bundles';
	/** Part of the bundle names, increase it when the generated content changes */
	private const FORMAT = 1;
	private const CACHE_TTL = 86400;

	private const COMMENT = '/\*[^*]*+(?:\*(?!/)[^*]*+)*+\*/';
	private const STRING = '"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'';
	private const URL = 'url\(\s*+(?:' . self::STRING . '|[^)"\'\s]*+)\s*+\)';

	private ICache $cache;

	public function __construct(
		private Factory $appDataFactory,
		private IURLGenerator $urlGenerator,
		private IConfig $config,
		private LoggerInterface $logger,
		ICacheFactory $cacheFactory,
	) {
		$this->cache = $cacheFactory->createDistributed('asset-bundles');
	}

	public function isEnabled(): bool {
		return $this->config->getSystemValueBool('installed', false)
			&& !$this->config->getSystemValueBool('debug', false)
			&& $this->config->getSystemValueBool('bundle_assets', true);
	}

	/**
	 * @param list<Asset> $stylesheets in cascade order
	 * @return list<string> the URLs to load instead
	 */
	public function bundleStylesheets(array $stylesheets): array {
		return $this->bundle('css', $stylesheets, $this->buildStylesheets(...));
	}

	/**
	 * @param list<Asset> $scripts translation files, in loading order
	 * @return list<string> the URLs to load instead
	 */
	public function bundleTranslations(array $scripts): array {
		return $this->bundle('js', $scripts, $this->buildTranslations(...));
	}

	public function resetCache(): void {
		$this->cache->clear();
		foreach (['css', 'js'] as $type) {
			try {
				$this->appDataFactory->get($type)->getFolder(self::FOLDER)->delete();
			} catch (NotFoundException) {
				// nothing was bundled yet
			}
		}
	}

	/**
	 * @param 'css'|'js' $type
	 * @param list<Asset> $assets
	 * @param \Closure(list<Asset>): list<string|array{url: string}> $build returns the content of
	 *                                                                      each bundle and the assets to load on their own
	 * @return list<string>
	 */
	private function bundle(string $type, array $assets, \Closure $build): array {
		$urls = array_column($assets, 'url');
		if (count($assets) < 2) {
			return $urls;
		}

		try {
			$key = $this->getKey($assets);
			$cached = $this->cache->get($type . $key);
			if (is_string($cached)) {
				return $this->getUrls($type, $cached);
			}

			$folder = $this->getFolder($this->appDataFactory->get($type));
			try {
				$plan = $folder->getFile($key . '.json')->getContent();
			} catch (NotFoundException) {
				$plan = $this->write($folder, $type, $key, $build($assets));
			}
			$result = $this->getUrls($type, $plan);
			$this->cache->set($type . $key, $plan, self::CACHE_TTL);
			return $result;
		} catch (\Exception $e) {
			$this->logger->warning('Could not bundle the assets of the page, loading them separately', [
				'app' => 'core',
				'exception' => $e,
			]);
			return $urls;
		}
	}

	/**
	 * @param list<Asset> $assets
	 */
	private function getKey(array $assets): string {
		$parts = [self::FORMAT, \OC::$WEBROOT];
		foreach ($assets as ['path' => $path, 'url' => $url]) {
			$parts[] = $path . '|' . $url . '|' . (is_file($path) ? filemtime($path) . '|' . filesize($path) : '');
		}
		return hash('xxh128', implode("\n", $parts));
	}

	private function getFolder(IAppData $appData): ISimpleFolder {
		try {
			return $appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $appData->newFolder(self::FOLDER);
		}
	}

	/**
	 * Store the bundles and the plan listing them. The plan goes last because
	 * its existence marks the bundles as complete.
	 *
	 * @param 'css'|'js' $type
	 * @param list<string|array{url: string}> $parts
	 */
	private function write(ISimpleFolder $folder, string $type, string $key, array $parts): string {
		$plan = [];
		foreach ($parts as $index => $part) {
			if (is_array($part)) {
				$plan[] = ['url' => $part['url']];
				continue;
			}
			$name = $key . '-' . $index . '.' . $type;
			$gzip = gzencode($part, 9);
			if ($gzip !== false) {
				$this->writeFile($folder, $name . '.gzip', $gzip);
			}
			$this->writeFile($folder, $name, $part);
			$plan[] = ['bundle' => $name];
		}
		$plan = json_encode($plan, JSON_THROW_ON_ERROR);
		$this->writeFile($folder, $key . '.json', $plan);
		return $plan;
	}

	private function writeFile(ISimpleFolder $folder, string $name, string $content): void {
		if (!$folder->fileExists($name)) {
			$folder->newFile($name, $content);
			return;
		}
		// A complete file may already be in use by a parallel request, an
		// incomplete one is left over from an aborted request
		$file = $folder->getFile($name);
		if ((int)$file->getSize() !== strlen($content)) {
			$file->putContent($content);
		}
	}

	/**
	 * @param 'css'|'js' $type
	 * @return list<string>
	 */
	private function getUrls(string $type, string $plan): array {
		$route = $type === 'css' ? 'core.Css.getCss' : 'core.Js.getJs';
		return array_map(
			fn (array $part): string => $part['url']
				?? $this->urlGenerator->linkToRoute($route, ['appName' => self::FOLDER, 'fileName' => $part['bundle']]),
			json_decode($plan, true, 4, JSON_THROW_ON_ERROR),
		);
	}

	/**
	 * @param list<Asset> $stylesheets
	 * @return list<string|array{url: string}>
	 */
	private function buildStylesheets(array $stylesheets): array {
		$parts = [];
		$run = [];
		$flush = function () use (&$parts, &$run): void {
			if (count($run) > 1) {
				$parts[] = $this->joinStylesheets(array_merge(...array_column($run, 'chunks')));
			} elseif ($run !== []) {
				$parts[] = ['url' => $run[0]['url']];
			}
			$run = [];
		};

		foreach ($stylesheets as ['path' => $path, 'url' => $url]) {
			$chunks = $this->flattenStylesheet($path, dirname(explode('?', $url, 2)[0]));
			if ($chunks === null) {
				$flush();
				$parts[] = ['url' => $url];
			} else {
				$run[] = ['url' => $url, 'chunks' => $chunks];
			}
		}
		$flush();
		return $parts;
	}

	/**
	 * A stylesheet that is imported repeatedly only counts at its last position
	 * in the cascade. Layers are the exception, they are ordered by first use.
	 *
	 * @param list<array{path: string, css: string}> $chunks
	 */
	private function joinStylesheets(array $chunks): string {
		$css = array_column($chunks, 'css');
		if (!array_any($css, static fn (string $content): bool => str_contains($content, '@layer'))) {
			$last = array_flip(array_column($chunks, 'path'));
			$css = array_filter($css, static fn (int $i): bool => $last[$chunks[$i]['path']] === $i, ARRAY_FILTER_USE_KEY);
		}
		return implode("\n", $css) . "\n";
	}

	/**
	 * Resolve the imports of a stylesheet and make its references absolute
	 *
	 * @param string $baseUrl URL of the directory the stylesheet is in
	 * @param list<string> $parents paths of the importing stylesheets
	 * @return list<array{path: string, css: string}>|null null if it has to be loaded on its own
	 */
	private function flattenStylesheet(string $path, string $baseUrl, array $parents = []): ?array {
		$realPath = realpath($path);
		if ($realPath === false || !str_ends_with($realPath, '.css') || in_array($realPath, $parents, true)) {
			return null;
		}
		$css = file_get_contents($realPath);
		if ($css === false) {
			return null;
		}
		$css = preg_replace('~\A(?:\xEF\xBB\xBF)?(?:@charset "utf-8";)?~i', '', $css);

		$chunks = [];
		$import = '~\A(?:\s++|' . self::COMMENT . ')*+@import\s*+(' . self::URL . '|' . self::STRING . ')\s*+;~is';
		while (preg_match($import, $css, $match) === 1) {
			$target = trim(preg_replace('~\Aurl\(\s*+(.*?)\s*+\)\z~is', '$1', $match[1]), '"\'');
			if (!$this->isRelative($target)) {
				return null;
			}
			$target = explode('?', $target, 2)[0];
			$imported = $this->flattenStylesheet(
				dirname($realPath) . '/' . $target,
				dirname($baseUrl . '/' . $target),
				[...$parents, $realPath],
			);
			if ($imported === null) {
				return null;
			}
			array_push($chunks, ...$imported);
			$css = substr($css, strlen($match[0]));
		}

		if (!$this->isSelfContained($css)) {
			return null;
		}
		$css = $this->rebaseUrls($css, $baseUrl);
		if ($css === null) {
			return null;
		}
		$chunks[] = ['path' => $realPath, 'css' => $css];
		return $chunks;
	}

	/**
	 * Whether the rules mean the same, and leave others alone, when
	 * the stylesheet is concatenated with others
	 */
	private function isSelfContained(string $css): bool {
		$code = preg_replace('~' . self::COMMENT . '~s', '', $css);
		if ($code === null || preg_match('~@(?:import|charset|namespace)\b|image-set\(\s*+["\']~i', $code) !== 0) {
			return false;
		}
		$code = preg_replace('~' . self::URL . '|' . self::STRING . '~is', '', $code);
		if ($code === null || str_contains($code, '/*') || strpbrk($code, '"\'') !== false) {
			return false;
		}
		$code = trim($code);
		return ($code === '' || str_ends_with($code, '}') || str_ends_with($code, ';'))
			&& substr_count($code, '{') === substr_count($code, '}');
	}

	private function rebaseUrls(string $css, string $baseUrl): ?string {
		return preg_replace_callback(
			'~' . self::COMMENT . '|' . self::URL . '|' . self::STRING . '~is',
			function (array $match) use ($baseUrl): string {
				if (preg_match('~\Aurl\(\s*+(["\']?)(.*)\z~is', $match[0], $url) !== 1 || !$this->isRelative($url[2])) {
					return $match[0];
				}
				return 'url(' . $url[1] . $baseUrl . '/' . $url[2];
			},
			$css,
		);
	}

	private function isRelative(string $url): bool {
		return preg_match('~\A(?:[a-z][a-z0-9+.-]*+:|[/#)"\'])~i', $url) === 0 && $url !== '';
	}

	/**
	 * Only files in the generated format are combined, as a syntax error in
	 * one file would otherwise disable the translations of every app
	 *
	 * @param list<Asset> $scripts
	 * @return list<string|array{url: string}>
	 */
	private function buildTranslations(array $scripts): array {
		$bundle = '';
		$separate = [];
		foreach ($scripts as ['path' => $path, 'url' => $url]) {
			$content = is_file($path) ? file_get_contents($path) : false;
			if ($content !== false && $this->isTranslation($content)) {
				$bundle .= trim($content) . "\n";
			} else {
				$separate[] = ['url' => $url];
			}
		}
		return $bundle === '' ? $separate : [$bundle, ...$separate];
	}

	private function isTranslation(string $content): bool {
		if (preg_match('~\A\s*+OC\.L10N\.register\((.*)\);\s*\z~s', $content, $match) !== 1) {
			return false;
		}
		// The arguments are JSON apart from trailing commas
		return json_validate('[' . $match[1] . ']')
			|| json_validate('[' . preg_replace('~,(\s*+[}\]])~', '$1', $match[1]) . ']');
	}
}

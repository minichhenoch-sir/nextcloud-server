<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Dashboard\Tests;

use OC\Accounts\Account;
use OCA\Dashboard\Service\DashboardService;
use OCP\Accounts\IAccountManager;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\IUser;
use OCP\IUserManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DashboardServiceTest extends TestCase {

	private IUserConfig&MockObject $userConfig;
	private IAppConfig&MockObject $appConfig;
	private IUserManager&MockObject $userManager;
	private IAccountManager&MockObject $accountManager;
	private IManager&MockObject $dashboardManager;
	private LoggerInterface&MockObject $logger;
	private DashboardService $service;

	protected function setUp(): void {
		parent::setUp();

		$this->userConfig = $this->createMock(IUserConfig::class);
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->userManager = $this->createMock(IUserManager::class);
		$this->accountManager = $this->createMock(IAccountManager::class);
		$this->dashboardManager = $this->createMock(IManager::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$this->service = new DashboardService(
			$this->userConfig,
			$this->appConfig,
			'alice',
			$this->userManager,
			$this->accountManager,
			$this->dashboardManager,
			$this->logger,
		);
	}

	public function testGetWidgetsDescribesSupportedApis(): void {
		$legacy = $this->createMock(IWidget::class);
		$legacy->method('getId')->willReturn('legacy');
		$api = $this->createMock(IAPIWidgetV2::class);
		$api->method('getId')->willReturn('api');
		$this->dashboardManager->method('getWidgets')
			->willReturn(['legacy' => $legacy, 'api' => $api]);

		$widgets = $this->service->getWidgets();

		$this->assertSame(['legacy', 'api'], array_keys($widgets));
		$this->assertSame([], $widgets['legacy']['item_api_versions']);
		$this->assertSame([2], $widgets['api']['item_api_versions']);
	}

	public function testGetWidgetsSurvivesFailingButtons(): void {
		$broken = $this->createMock(IButtonWidget::class);
		$broken->method('getId')->willReturn('broken');
		$broken->method('getWidgetButtons')->willThrowException(new \RuntimeException());
		$working = $this->createMock(IButtonWidget::class);
		$working->method('getId')->willReturn('working');
		$working->method('getWidgetButtons')
			->with('alice')
			->willReturn([new WidgetButton(WidgetButton::TYPE_MORE, 'https://example.com', 'More')]);
		$this->dashboardManager->method('getWidgets')
			->willReturn(['broken' => $broken, 'working' => $working]);
		$this->logger->expects($this->once())->method('error');

		$widgets = $this->service->getWidgets();

		$this->assertArrayNotHasKey('buttons', $widgets['broken']);
		$this->assertSame([['type' => 'more', 'text' => 'More', 'link' => 'https://example.com']], $widgets['working']['buttons']);
	}

	public function testGetLayoutRemovesEmptyAndDuplicateEntries(): void {
		$this->appConfig->method('getAppValueString')
			->with('layout', 'recommendations,spreed,mail,calendar')
			->willReturn('recommendations,spreed,mail,calendar');
		$this->userConfig->method('getValueString')
			->with('alice', 'dashboard', 'layout', 'recommendations,spreed,mail,calendar')
			->willReturn('spreed,,mail,mail,calendar,spreed');

		$layout = $this->service->getLayout();

		$this->assertSame(['spreed', 'mail', 'calendar'], $layout);
	}

	public function testSanitizeLayoutRemovesEmptyAndDuplicateEntries(): void {
		$layout = $this->service->sanitizeLayout(['files', 'calendar', 'files', '', 'mail', 'calendar']);

		$this->assertSame(['files', 'calendar', 'mail'], $layout);
	}

	public function testGetBirthdate(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')
			->willReturn($user);

		$account = new Account($user);
		$account->setProperty(
			IAccountManager::PROPERTY_BIRTHDATE,
			'2024-12-10T00:00:00.000Z',
			IAccountManager::SCOPE_LOCAL,
			IAccountManager::VERIFIED,
		);

		$this->accountManager->method('getAccount')
			->willReturn($account);

		$birthdate = $this->service->getBirthdate();

		$this->assertEquals('2024-12-10T00:00:00.000Z', $birthdate);
	}

	public function testGetBirthdatePropertyDoesNotExist(): void {
		$user = $this->createMock(IUser::class);
		$this->userManager->method('get')
			->willReturn($user);

		$account = new Account($user);
		$this->accountManager->method('getAccount')
			->willReturn($account);

		$birthdate = $this->service->getBirthdate();

		$this->assertEquals('', $birthdate);
	}

	public function testGetBirthdateUserNotFound(): void {
		$this->userManager->method('get')
			->willReturn(null);

		$birthdate = $this->service->getBirthdate();

		$this->assertEquals('', $birthdate);
	}

	public function testGetBirthdateNoUserId(): void {
		$service = new DashboardService(
			$this->userConfig,
			$this->appConfig,
			null,
			$this->userManager,
			$this->accountManager,
			$this->dashboardManager,
			$this->logger,
		);

		$birthdate = $service->getBirthdate();

		$this->assertEquals('', $birthdate);
	}

}

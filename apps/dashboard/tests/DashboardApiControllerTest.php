<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Dashboard\Tests;

use OCA\Dashboard\Controller\DashboardApiController;
use OCA\Dashboard\Service\DashboardService;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IManager;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class DashboardApiControllerTest extends TestCase {

	public function testFailingWidgetDoesNotAffectOtherWidgets(): void {
		$broken = $this->createMock(IAPIWidgetV2::class);
		$broken->method('getId')->willReturn('broken');
		$broken->method('getItemsV2')->willThrowException(new \RuntimeException());
		$working = $this->createMock(IAPIWidgetV2::class);
		$working->method('getId')->willReturn('working');
		$working->method('getItemsV2')->willReturn(new WidgetItems([], 'Nothing here'));
		$dashboardManager = $this->createMock(IManager::class);
		$dashboardManager->method('getWidgets')
			->willReturn(['broken' => $broken, 'working' => $working]);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$controller = new DashboardApiController(
			'dashboard',
			$this->createMock(IRequest::class),
			$dashboardManager,
			$this->createMock(IAppConfig::class),
			$this->createMock(IUserConfig::class),
			'alice',
			$this->createMock(DashboardService::class),
			$logger,
		);

		$items = $controller->getWidgetItemsV2(widgets: ['broken', 'working'])->getData();

		$this->assertSame(['working'], array_keys($items));
		$this->assertSame('Nothing here', $items['working']['emptyContentMessage']);
	}
}

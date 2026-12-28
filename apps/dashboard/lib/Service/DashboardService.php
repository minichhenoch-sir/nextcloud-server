<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Dashboard\Service;

use JsonException;
use OCA\Dashboard\ResponseDefinitions;
use OCP\Accounts\IAccountManager;
use OCP\Accounts\PropertyDoesNotExistException;
use OCP\AppFramework\Services\IAppConfig;
use OCP\Config\IUserConfig;
use OCP\Dashboard\IAPIWidget;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\IManager;
use OCP\Dashboard\IOptionWidget;
use OCP\Dashboard\IReloadableWidget;
use OCP\Dashboard\IWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetOptions;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @psalm-import-type DashboardWidget from ResponseDefinitions
 */
class DashboardService {
	public function __construct(
		private IUserConfig $userConfig,
		private IAppConfig $appConfig,
		private ?string $userId,
		private IUserManager $userManager,
		private IAccountManager $accountManager,
		private IManager $dashboardManager,
		private LoggerInterface $logger,
	) {

	}

	/**
	 * Get the metadata of all widgets available to the current user
	 *
	 * @return array<string, DashboardWidget>
	 */
	public function getWidgets(): array {
		return array_map(function (IWidget $widget) {
			$options = ($widget instanceof IOptionWidget) ? $widget->getWidgetOptions() : WidgetOptions::getDefault();
			$data = [
				'id' => $widget->getId(),
				'title' => $widget->getTitle(),
				'order' => $widget->getOrder(),
				'icon_class' => $widget->getIconClass(),
				'icon_url' => ($widget instanceof IIconWidget) ? $widget->getIconUrl() : '',
				'widget_url' => $widget->getUrl(),
				'item_icons_round' => $options->withRoundItemIcons(),
				'item_api_versions' => [],
				'reload_interval' => 0,
			];
			if ($widget instanceof IButtonWidget) {
				try {
					$data['buttons'] = array_map(function (WidgetButton $button) {
						return [
							'type' => $button->getType(),
							'text' => $button->getText(),
							'link' => $button->getLink(),
						];
					}, $widget->getWidgetButtons($this->userId));
				} catch (Throwable $e) {
					$this->logger->error('Could not load buttons of dashboard widget {widget}', [
						'widget' => $widget->getId(),
						'exception' => $e,
					]);
				}
			}
			if ($widget instanceof IReloadableWidget) {
				$data['reload_interval'] = $widget->getReloadInterval();
			}
			if ($widget instanceof IAPIWidget) {
				$data['item_api_versions'][] = 1;
			}
			if ($widget instanceof IAPIWidgetV2) {
				$data['item_api_versions'][] = 2;
			}
			return $data;
		}, $this->dashboardManager->getWidgets());
	}

	/**
	 * @return list<string>
	 */
	public function getLayout(): array {
		$systemDefault = $this->appConfig->getAppValueString('layout', 'recommendations,spreed,mail,calendar');
		return $this->sanitizeLayout(
			explode(',', $this->userConfig->getValueString($this->userId, 'dashboard', 'layout', $systemDefault)),
		);
	}

	/**
	 * @param list<string> $layout
	 * @return list<string>
	 */
	public function sanitizeLayout(array $layout): array {
		$seen = [];
		$result = [];
		foreach ($layout as $value) {
			if ($value === '' || isset($seen[$value])) {
				continue;
			}

			$seen[$value] = true;
			$result[] = $value;
		}

		return $result;
	}

	/**
	 * @return list<string>
	 */
	public function getStatuses(): array {
		$configStatuses = $this->userConfig->getValueString($this->userId, 'dashboard', 'statuses');
		try {
			// Parse the old format
			/** @var array<string, bool> $statuses */
			$statuses = json_decode($configStatuses, true, 512, JSON_THROW_ON_ERROR);
			// We avoid getting an empty array as it will not produce an object in UI's JS
			return array_keys(array_filter($statuses, static fn (bool $value) => $value));
		} catch (JsonException) {
			return array_values(array_filter(explode(',', $configStatuses), fn (string $value) => $value !== ''));
		}
	}

	public function getBirthdate(): string {
		if ($this->userId === null) {
			return '';
		}

		$user = $this->userManager->get($this->userId);
		if ($user === null) {
			return '';
		}

		$account = $this->accountManager->getAccount($user);

		try {
			$birthdate = $account->getProperty(IAccountManager::PROPERTY_BIRTHDATE);
		} catch (PropertyDoesNotExistException) {
			return '';
		}

		return $birthdate->getValue();
	}
}

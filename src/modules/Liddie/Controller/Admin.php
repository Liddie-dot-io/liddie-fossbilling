<?php

declare(strict_types=1);

/**
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Liddie\Controller;

class Admin implements \FOSSBilling\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function fetchNavigation(): array
    {
        return [
            'subpages' => [
                [
                    'location' => 'extensions',
                    'index' => 4100,
                    'label' => __trans('Liddie'),
                    'uri' => $this->di['url']->adminLink('liddie'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Box_App &$app): void
    {
        $app->get('/liddie', 'get_index', [], static::class);
    }

    public function get_index(\Box_App $app): string
    {
        $this->di['is_admin_logged'];
        $overview = $this->di['api_admin']->liddie_overview();

        return $app->render('mod_liddie_index', ['liddie' => $overview]);
    }
}

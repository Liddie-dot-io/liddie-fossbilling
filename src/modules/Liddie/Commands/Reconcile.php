<?php

declare(strict_types=1);

/**
 * php console.php liddie:reconcile
 *
 * Copyright 2026 Liddie. SPDX-License-Identifier: Apache-2.0
 */

namespace Box\Mod\Liddie\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'liddie:reconcile',
    description: 'Reads back the Liddie payments of invoices still awaiting payment and applies them',
    hidden: false
)]
class Reconcile extends Command implements \FOSSBilling\InjectionAwareInterface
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

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $service = $this->di['mod_service']('liddie');
        $report = $service->runPaymentCheck();
        if (!$report['ran']) {
            $output->writeln('Liddie: the gateway is not installed or not configured; nothing to check.');

            return Command::SUCCESS;
        }
        $output->writeln(sprintf(
            'Liddie: checked %d invoice(s), marked %d paid, held %d for review, completed %d pending application(s), %d failure(s)%s.',
            $report['checked'],
            $report['paid'],
            $report['held'],
            $report['completed'],
            $report['failures'],
            $report['stopped'] !== null ? ', stopped early: ' . $report['stopped'] : '',
        ));

        return $report['failures'] > 0 || $report['stillDue'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}

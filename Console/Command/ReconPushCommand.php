<?php

/**
 * IronCart_Scan — `bin/magento ironcart:recon:push`.
 *
 * Sends the Recon events now, or prints them with `--dry-run`. See
 * docs/RECON.md.
 *
 * @copyright Copyright (c) Ironcart (https://ironcart.dev)
 * @license   MIT
 */

declare(strict_types=1);

namespace IronCart\Scan\Console\Command;

use IronCart\Scan\Recon\Pusher;
use IronCart\Scan\Recon\PushException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI entry point of the Recon sender.
 */
class ReconPushCommand extends Command
{
    public const COMMAND_NAME = 'ironcart:recon:push';

    public const OPTION_DRY_RUN = 'dry-run';

    public const EXIT_OK = 0;
    public const EXIT_FAILURE = 1;
    public const EXIT_NOT_CONFIGURED = 2;

    public function __construct(
        private readonly Pusher $pusher,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription((string) __('Send the Composer package list, Magento version and module health to Recon. Needs a Recon connection key.'))
            ->addOption(
                self::OPTION_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                (string) __('Print the exact JSON of each event, one per line, and send nothing.')
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->pusher->isConfigured()) {
            $output->writeln(sprintf(
                '<comment>%s</comment>',
                (string) __('No Recon connection key is configured. Nothing was collected or sent.')
            ));
            return self::EXIT_NOT_CONFIGURED;
        }

        try {
            if ($input->getOption(self::OPTION_DRY_RUN)) {
                foreach ($this->pusher->preview() as $body) {
                    // Raw: the formatter would eat anything that looks like a tag.
                    $output->writeln($body, OutputInterface::OUTPUT_RAW);
                }
                return self::EXIT_OK;
            }

            foreach ($this->pusher->push() as $type => $result) {
                $output->writeln(sprintf('<info>%s: %s</info>', $type, $result));
            }
            return self::EXIT_OK;
        } catch (PushException $e) {
            $output->writeln(sprintf('<error>%s</error>', $e->getMessage()));
            return self::EXIT_FAILURE;
        }
    }
}

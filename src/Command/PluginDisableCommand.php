<?php

declare(strict_types=1);

namespace App\Command;

use App\Plugin\PluginManager;
use App\Plugin\PluginRegistry;
use App\Module\Application\DisableImpact;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:plugin:disable', description: 'Disable an installed plugin')]
final class PluginDisableCommand extends Command
{
    public function __construct(
        private readonly PluginRegistry $registry,
        private readonly PluginManager $pluginManager,
        private readonly DisableImpact $impact,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('code', InputArgument::REQUIRED, 'Plugin code');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Confirm disabling a protected module or driver');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $plugin = $this->registry->findByCode((string) $input->getArgument('code'));
        if (null === $plugin) {
            $io->error('Plugin not found.');

            return Command::FAILURE;
        }

        $counts = $this->impact->forPlugin($plugin);
        if ($counts['confirmation']) {
            $io->warning(sprintf('%s: %d active services and %d active plans; only enabled module: %s. This changes the plugin row only; gating comes in later phases.', $plugin->getCode(), $counts['services'], $counts['plans'], $counts['onlyModule'] ? 'yes' : 'no'));
            if (!$input->getOption('force')) {
                $io->error('Use --force to confirm.');

                return Command::FAILURE;
            }
        }
        $this->pluginManager->disable($plugin);
        $io->success(sprintf('Plugin %s disabled.', $plugin->getCode()));

        return Command::SUCCESS;
    }
}

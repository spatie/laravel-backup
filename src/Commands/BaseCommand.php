<?php

namespace Spatie\Backup\Commands;

use Spatie\Backup\Config\Config;
use Spatie\Backup\Notifications\EventHandler;
use Spatie\Backup\Support\BackupLogger;
use Spatie\Backup\Tasks\Cleanup\CleanupStrategy;
use Spatie\SignalAwareCommand\SignalAwareCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\SignalRegistry\SignalRegistry;

abstract class BaseCommand extends SignalAwareCommand
{
    /** @var array<int> */
    protected array $handlesSignals = [];

    public function __construct(protected Config $config)
    {
        if ($this->runningInConsole() && SignalRegistry::isSupported()) {
            $this->handlesSignals[] = SIGINT;
        }

        parent::__construct();
    }

    public function run(InputInterface $input, OutputInterface $output): int
    {
        app(BackupLogger::class)->onMessage(function (string $level, string $message) {
            match ($level) {
                'error' => $this->error($message),
                'warning' => $this->warn($message),
                default => $this->info($message),
            };
        });

        $notificationsEnabled = EventHandler::isEnabled();
        $originalBackupConfig = config('backup');
        $originalConfig = app(Config::class);
        $originalCommandConfig = $this->config;
        $originalCleanupStrategy = app()->getBindings()[CleanupStrategy::class];

        try {
            return parent::run($input, $output);
        } finally {
            $notificationsEnabled ? EventHandler::enable() : EventHandler::disable();

            config()->set('backup', $originalBackupConfig);
            $this->config = $originalCommandConfig;

            app()->instance(Config::class, $originalConfig);
            app()->bind(CleanupStrategy::class, $originalCleanupStrategy['concrete'], $originalCleanupStrategy['shared']);
        }
    }

    /**
     * Make the config file passed via `--config` the active backup config for
     * the duration of this command. Everything that resolves the config from the
     * container (`app(Config::class)`) or reads `config('backup.*')` directly
     * needs to see the alternate config as well, not just the command itself.
     */
    protected function resolveConfig(): Config
    {
        $configArray = config($this->option('config'));
        $config = Config::fromArray($configArray);

        config()->set('backup', $configArray);

        app()->instance(Config::class, $config);
        app()->bind(CleanupStrategy::class, $config->cleanup->strategy);

        return $config;
    }

    protected function runningInConsole(): bool
    {
        return in_array(PHP_SAPI, ['cli', 'phpdbg']);
    }

    /** @return array<int> */
    public function getSubscribedSignals(): array
    {
        return $this->handlesSignals;
    }
}

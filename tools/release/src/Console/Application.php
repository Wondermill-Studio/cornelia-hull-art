<?php

declare(strict_types=1);

namespace Release\Console;

use Release\Version;
use Symfony\Component\Console\Application as Console;

final class Application extends Console
{
    public function __construct(string $repository)
    {
        parent::__construct('release', Version::TOOL);

        $this->addCommands([
            new BuildCommand($repository),
            new InspectCommand,
            new BackupKeygenCommand,
            new BackupSealCommand,
            new BackupVerifyCommand,
            new PlanCommand($repository),
            new RecoverCommand($repository),
            new StatusCommand($repository),
            new InstallCommand($repository),
            new SettingsCommand($repository),
            new DeployCommand($repository),
            new RollbackCommand($repository),
            new BackupCommand($repository),
            new HelperCommand($repository),
        ]);
    }
}

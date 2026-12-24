<?php

namespace SumoCoders\FrameworkCoreBundle\Command\Maintenance;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'sumo:maintenance:create-pr-for-outdated-dependencies',
    description: 'Create PR for outdated dependencies (Importmap and Composer)',
)]
// @mago-expect lint:kan-defect,cyclomatic-complexity
class CreatePrForOutdatedDependenciesCommand
{
    private SymfonyStyle $io;

    /**
     * @var array<int,array{
     *     id: int,
     *     title: string,
     *     target_branch: string}
     *     >
     */
    private array $openMergeRequests = [];

    private ?string $originalBranch = null;

    private Application $application;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function __invoke(InputInterface $input, OutputInterface $output, Application $application): int
    {
        $this->application = $application;
        $this->io = new SymfonyStyle($input, $output);
        $this->openMergeRequests = $this->listOpenMergeRequests();

        $this->checkImportmap();
        $this->checkComposer();

        return Command::SUCCESS;
    }

    private function checkImportmap(): void
    {
        if ($this->hasMergeRequest('Update importmap dependencies', $this->getOriginalBranch())) {
            $this->io->warning('There is already a merge request for updating importmap dependencies.');

            return;
        }

        $output = (string) $this->runConsoleCommand(
            [
                'command' => 'importmap:outdated',
                '--no-interaction' => true,
                '--format' => 'json',
            ],
            true,
            false,
            true,
        );

        if ($output === '') {
            return;
        }

        // @mago-expect analysis:mixed-assignment
        $outdatedPackages = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        // @mago-expect analysis:mixed-argument
        $semverSafeUpdatePackages = self::selectImportmapUpdates($outdatedPackages);

        if (count($semverSafeUpdatePackages) === 0) {
            return;
        }

        $this->createPullRequest(
            date('YmdHi') . '-update-importmap-dependencies',
            date('d/m/Y') . ' Update importmap dependencies',
            [$this, 'runImportmapUpdateCommands'],
            [$semverSafeUpdatePackages],
        );

        $this->io->success('Created a merge request for updating importmap dependencies.');
    }

    /**
     * Keeps the semver-safe updates whose latest version is a stable release. importmap:outdated takes npm's
     * "latest" dist-tag as-is, and some packages publish pre-releases (e.g. 2.11.10-rc.2) under that tag.
     *
     * @param array<int,array{
     *   name: string,
     *   current: string,
     *   latest: string,
     *   latest-status: string,
     *   }> $outdatedPackages
     *
     * @return array<int,array{
     *   name: string,
     *   current: string,
     *   latest: string,
     *   latest-status: string,
     *   }>
     */
    public static function selectImportmapUpdates(array $outdatedPackages): array
    {
        return array_values(array_filter(
            $outdatedPackages,
            // @mago-expect analysis:imprecise-type
            static fn (array $package): bool => $package['latest-status'] === 'semver-safe-update'
            && !str_contains($package['latest'], '-'),
        ));
    }

    /**
     * @param array<int,array{
     *   name: string,
     *   current: string,
     *   latest: string,
     *   }> $packages
     */
    private function runImportmapUpdateCommands(array $packages): void
    {
        $versionMessages = [];
        foreach ($packages as $package) {
            $this->runConsoleCommand(
                [
                    'command' => 'importmap:update',
                    'packages' => [$package['name']],
                    '--no-interaction' => true,
                    '--ansi' => true,
                ],
                true,
                true,
            );

            $this->runCommand(['git', 'add', 'importmap.php']);
            $versionMessages[] = sprintf(
                '  * %1$s (%2$s → %3$s)',
                $package['name'],
                $package['current'],
                $package['latest'],
            );
        }

        $commitMessage = 'chore(importmap): Update importmap dependencies' . "\n\n" . implode("\n", $versionMessages);
        $this->runCommand(
            [
                'git',
                'commit',
                '--allow-empty',
                '--no-verify',
                '--message',
                $commitMessage,
            ],
        );
    }

    private function checkComposer(): void
    {
        if ($this->hasMergeRequest('Update composer dependencies', $this->getOriginalBranch())) {
            $this->io->warning('There is already a merge request for updating composer dependencies.');

            return;
        }

        $outdatedPackages = (string) $this->runCommand(
            ['composer', 'outdated', '--direct', '--minor-only', '--no-scripts', '--format=json'],
            true,
            false,
            true,
        );

        if ($outdatedPackages === '') {
            return;
        }

        // @mago-expect analysis:mixed-assignment
        $outdatedPackages = json_decode($outdatedPackages, true, 512, JSON_THROW_ON_ERROR);
        // @mago-expect analysis:mixed-argument
        if (!array_key_exists('installed', $outdatedPackages)) {
            return;
        }

        $semverSafeUpdatePackages = array_filter(
            // @mago-expect analysis:mixed-array-access,mixed-argument
            $outdatedPackages['installed'],
            // @mago-expect analysis:imprecise-type
            static function (array $package): bool {
                if ($package['abandoned']) {
                    return false;
                }

                return $package['latest-status'] === 'semver-safe-update';
            },
        );

        if (count($semverSafeUpdatePackages) === 0) {
            return;
        }

        $this->createPullRequest(
            date('YmdHi') . '-update-composer-dependencies',
            date('d/m/Y') . ' Update composer dependencies',
            [$this, 'runComposerUpdateCommands'],
            [$semverSafeUpdatePackages],
        );

        $this->io->success('Created a merge request for updating composer dependencies.');
    }

    /**
     * Updates a single package, without touching any other package. Nothing is installed, as that would replace the
     * code of the running command.
     *
     * @return array<int,string>
     */
    public static function buildComposerUpdateCommand(string $packageName, string|bool $symfonyBinary): array
    {
        return self::composerUpdate([$packageName], ['--no-plugins'], $symfonyBinary);
    }

    /**
     * Updates packages that can't be updated one by one because they need a newer version of another locked package.
     * All outdated packages have to be passed, as the conflicting package is often a dependency of one of the others.
     *
     * Plugins stay enabled because Symfony Flex enforces `extra.symfony.require`. Without it, indirect Symfony packages
     * would be updated to a newer minor version than the project allows.
     *
     * @param array<int,string> $packageNames
     *
     * @return array<int,string>
     */
    public static function buildCombinedComposerUpdateCommand(array $packageNames, string|bool $symfonyBinary): array
    {
        return self::composerUpdate(
            $packageNames,
            ['--with-all-dependencies', '--minimal-changes'],
            $symfonyBinary,
        );
    }

    /**
     * @param array<int,string> $packageNames
     * @param array<int,string> $options
     *
     * @return array<int,string>
     */
    private static function composerUpdate(array $packageNames, array $options, string|bool $symfonyBinary): array
    {
        $command = [
            'composer',
            'update',
            ...array_values($packageNames),
            ...$options,
            '--no-install',
            '--no-interaction',
            '--ansi',
            '--no-audit',
            '--no-scripts',
            '--no-progress',
        ];

        // prepend symfony binary if available
        if (is_string($symfonyBinary)) {
            array_unshift($command, $symfonyBinary);
        }

        return $command;
    }

    /**
     * Lists the packages that were really updated. The latest available version can't be used for this, as the version
     * constraints of the project may only allow an older one.
     *
     * @param array<int,string>    $packageNames
     * @param array<string,string> $versionsBefore
     * @param array<string,string> $versionsAfter
     *
     * @return array<int,string>
     */
    public static function buildVersionMessages(array $packageNames, array $versionsBefore, array $versionsAfter): array
    {
        $versionMessages = [];
        foreach ($packageNames as $packageName) {
            $before = $versionsBefore[$packageName] ?? null;
            $after = $versionsAfter[$packageName] ?? null;
            if ($before === null || $after === null || $before === $after) {
                continue;
            }

            $versionMessages[] = sprintf('  * %1$s (%2$s → %3$s)', $packageName, $before, $after);
        }

        return $versionMessages;
    }

    /**
     * @return array<string,string>
     */
    public static function lockedVersions(string $composerLock): array
    {
        /**
         * @var array{
         *   packages: list<array{name: string, version: string}>,
         *   packages-dev: list<array{name: string, version: string}>,
         * } $lock
         */
        $lock = json_decode($composerLock, true, 512, JSON_THROW_ON_ERROR);

        return array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
    }

    private function readComposerLock(): string
    {
        $composerLock = file_get_contents('composer.lock');
        if ($composerLock === false) {
            throw new \RuntimeException('Could not read composer.lock.');
        }

        return $composerLock;
    }

    /**
     * @param array<int,array{
     *   name: string,
     *   version: string,
     *   latest: string,
     *   }> $packages
     */
    private function runComposerUpdateCommands(array $packages): void
    {
        $symfonyBinary = $this->findCommand('symfony');
        $versionsBefore = self::lockedVersions($this->readComposerLock());
        $failedPackages = [];
        foreach ($packages as $package) {
            try {
                $this->runCommand(
                    self::buildComposerUpdateCommand($package['name'], $symfonyBinary),
                    true,
                    true,
                );
            } catch (ProcessFailedException) {
                $failedPackages[] = $package['name'];
            }
        }

        if ($failedPackages !== []) {
            $this->io->warning(
                'Could not be updated separately, retrying in one combined update: ' . implode(', ', $failedPackages),
            );
            $this->runCommand(
                self::buildCombinedComposerUpdateCommand(array_column($packages, 'name'), $symfonyBinary),
                true,
                true,
            );
        }

        // Symfony Flex can update importmap.php during the combined update
        $this->runCommand([
            'git',
            'add',
            'composer.json',
            'composer.lock',
            'symfony.lock',
            'config/reference.php',
            'importmap.php',
        ]);

        $versionMessages = self::buildVersionMessages(
            array_column($packages, 'name'),
            $versionsBefore,
            self::lockedVersions($this->readComposerLock()),
        );
        $commitMessage = 'chore(composer): Update composer dependencies' . "\n\n" . implode("\n", $versionMessages);
        $this->runCommand(
            [
                'git',
                'commit',
                '--allow-empty',
                '--no-verify',
                '--message',
                $commitMessage,
            ],
        );
    }

    /**
     * @param callable|array{CreatePrForOutdatedDependenciesCommand,string} $commandsToRun
     * @param array<mixed>                                                  $arguments
     */
    private function createPullRequest(
        string $newBranchName,
        string $pullRequestTitle,
        callable|array $commandsToRun,
        array $arguments = [],
    ): void {
        // create new branch
        $this->runCommand(
            ['git', 'checkout', '-b', $newBranchName],
        );

        // run actual commands
        if (!is_callable($commandsToRun)) {
            throw new \InvalidArgumentException('The $commandsToRun parameter must be a callable.');
        }
        $commandsToRun(...$arguments);

        // push to remote
        $this->runCommand(
            [
                'git',
                'push',
                '-o merge_request.create',
                '-o merge_request.remove_source_branch',
                '-o merge_request.target=' . $this->getOriginalBranch(),
                '-o merge_request.title=' . $pullRequestTitle,
                '-o merge_request.description=This is an automated merge request. Please review the changes.',
            ],
            true,
            true,
        );

        // go back to original branch
        $this->runCommand(
            ['git', 'checkout', $this->getOriginalBranch()],
            false,
            false,
        );
    }

    // @phpstan-ignore missingType.iterableValue
    private function runCommand(
        // @mago-expect analysis:imprecise-type
        array $command,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $showInput = true,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $showOutput = false,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $returnOutput = false,
    ): mixed {
        $io = $this->io;
        if ($showInput) {
            // @mago-expect analysis:less-specific-nested-argument-type
            $io->writeln('  → ' . implode(' ', $command));
        }

        // @mago-expect analysis:less-specific-nested-argument-type
        $process = new Process($command);
        // @mago-expect lint:no-else-clause
        if ($showOutput) {
            // @mago-expect analysis:unused-parameter
            $output = static function (string $type, string $buffer) use ($io): void {
                $buffer = trim($buffer);
                $lines = explode("\n", $buffer);
                foreach ($lines as $line) {
                    $io->writeln('  ← ' . $line);
                }
            };
            $process->run($output);
        } else {
            $process->run();
        }

        if (!$process->isSuccessful()) {
            throw new ProcessFailedException($process);
        }

        if ($returnOutput) {
            return trim($process->getOutput());
        }

        return null;
    }

    // @phpstan-ignore missingType.iterableValue
    private function runConsoleCommand(
        // @mago-expect analysis:imprecise-type
        array $command,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $showInput = true,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $showOutput = false,
        // @mago-expect lint:no-boolean-flag-parameter
        bool $returnOutput = false,
    ): mixed {
        $io = $this->io;
        if ($showInput) {
            $commandString = [];
            // @mago-expect analysis:mixed-assignment
            foreach ($command as $key => $value) {
                if (is_bool($value) && $value) {
                    $commandString[] = $key;
                    continue;
                }
                if (is_array($value)) {
                    array_push($commandString, ...$value);
                    continue;
                }
                $commandString[] = $value;
            }

            // @mago-expect analysis:less-specific-nested-argument-type
            $io->writeln('  → bin/console ' . implode(' ', $commandString));
        }

        $output = new BufferedOutput(OutputInterface::VERBOSITY_NORMAL, true);
        $input = new ArrayInput($command);
        $input->setInteractive(false);
        $this->application->doRun($input, $output);
        $rawOutput = $output->fetch();

        if ($showOutput) {
            $lines = explode("\n", $rawOutput);
            foreach ($lines as $line) {
                $io->writeln('  ← ' . $line);
            }
        }

        if ($returnOutput) {
            return trim($rawOutput);
        }

        return null;
    }

    private function findCommand(string $command): string|bool
    {
        $process = new Process(['which', $command]);
        $process->run();

        if ($process->isSuccessful() && trim($process->getOutput()) !== '') {
            return trim($process->getOutput());
        }

        return false;
    }

    /**
     * @return array<int,array{
     *     id: int,
     *     title: string,
     *     target_branch: string}
     *     >
     */
    private function listOpenMergeRequests(): array
    {
        $gitlabUrl = getenv('CI_API_V4_URL');
        if ($gitlabUrl === false) {
            $gitlabUrl = 'https://git.sumocoders.be/api/v4';
        }
        $projectId = getenv('CI_PROJECT_ID');
        if ($projectId === false) {
            $output = (string) $this->runCommand(
                ['git', 'config', '--get', 'remote.origin.url'],
                false,
                false,
                true,
            );
            $matches = [];
            preg_match('/.*:(.+)\.git$/', $output, $matches);

            if (!array_key_exists(1, $matches)) {
                throw new \RuntimeException(
                    'Could not determine project ID from git remote URL.',
                );
            }

            $projectId = urlencode($matches[1]);
        }
        $gitlabToken = getenv('GITLAB_ACCESS_TOKEN');
        if ($gitlabToken === false) {
            $gitlabToken = getenv('SUMO_GITLAB_ACCESS_TOKEN');
        }
        if ($gitlabToken === false) {
            throw new \RuntimeException(
                'You need to set the SUMO_GITLAB_ACCESS_TOKEN environment variable.',
            );
        }

        $response = $this->httpClient->request(
            'GET',
            sprintf(
                '%1$s/projects/%2$s/merge_requests',
                $gitlabUrl,
                $projectId,
            ),
            [
                'headers' => [
                    'PRIVATE-TOKEN' => $gitlabToken,
                ],
                'query' => [
                    'state' => 'opened',
                    'per_page' => 100,
                ],
            ],
        );

        // @mago-expect analysis:mixed-assignment
        $data = json_decode($response->getContent(), false, 512, JSON_THROW_ON_ERROR);

        // @mago-expect analysis:mixed-argument
        if (count($data) === 0) {
            return [];
        }

        // @mago-expect lint:prefer-arrow-function
        // @mago-expect analysis:imprecise-type,mixed-argument,less-specific-nested-return-statement
        return array_map(
            static function (object $mergeRequest): array {
                // @mago-expect analysis:ambiguous-object-property-access(3)
                return [
                    // @phpstan-ignore property.notFound
                    'id' => $mergeRequest->id,
                    // @phpstan-ignore property.notFound
                    'title' => $mergeRequest->title,
                    // @phpstan-ignore property.notFound
                    'target_branch' => $mergeRequest->target_branch,
                ];
            },
            $data,
        );
    }

    private function hasMergeRequest(string $title, string $targetBranch): bool
    {
        foreach ($this->openMergeRequests as $mergeRequest) {
            if ($mergeRequest['target_branch'] !== $targetBranch) {
                continue;
            }

            if (stripos($mergeRequest['title'], $title) !== false) {
                return true;
            }
        }

        return false;
    }

    private function getOriginalBranch(): string
    {
        if ($this->originalBranch !== null) {
            return $this->originalBranch;
        }

        $branch = getenv('CI_COMMIT_BRANCH');
        if ($branch === false) {
            $branch = (string) $this->runCommand(
                ['git', 'rev-parse', '--abbrev-ref', 'HEAD'],
                false,
                false,
                true,
            );
        }
        $this->originalBranch = trim($branch);

        return $this->originalBranch;
    }
}

<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Webrium\Mcp\Console\Commands;
use Webrium\Mcp\Console\InstallCommand;
use Webrium\Mcp\Console\ListCommand;
use Webrium\Mcp\Console\MakeToolCommand;
use Webrium\Mcp\Console\ServeCommand;
use Webrium\Mcp\Console\ServerLoader;
use Webrium\Mcp\Exception\ConfigurationException;
use Webrium\Mcp\McpServer;
use Webrium\Mcp\Tests\Support\Mcp;

#[CoversClass(InstallCommand::class)]
#[CoversClass(MakeToolCommand::class)]
#[CoversClass(ListCommand::class)]
#[CoversClass(ServeCommand::class)]
#[CoversClass(ServerLoader::class)]
#[CoversClass(Commands::class)]
final class ConsoleCommandsTest extends TestCase
{
    private string $dir;

    private string $fixtures;

    protected function setUp(): void
    {
        $this->dir = Mcp::tempDir('webrium-mcp-console');
        $this->fixtures = dirname(__DIR__, 2) . '/Fixtures';
    }

    protected function tearDown(): void
    {
        Mcp::removeDir($this->dir);
    }

    public function testAllCommandsAreProvided(): void
    {
        $names = array_map(static fn (Command $command): ?string => $command->getName(), Commands::commands());

        $this->assertSame(['mcp:install', 'make:mcp-tool', 'mcp:list', 'mcp:serve'], $names);
    }

    public function testComposerJsonAnnouncesTheCommandProvider(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);
        $announced = $composer['extra']['webrium']['commands'] ?? [];

        $this->assertSame([Commands::class], $announced);
        $this->assertTrue(method_exists($announced[0], 'commands'));
    }

    public function testInstallCreatesTheServerDefinition(): void
    {
        $file = $this->dir . '/app/Mcp/server.php';
        $tester = new CommandTester(new InstallCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute(['--server' => $file, '--name' => 'BotSprig']));
        $this->assertFileExists($file);
        $this->assertDirectoryExists($this->dir . '/app/Mcp/Tools');
        $this->assertStringContainsString("McpServer::create('BotSprig', '1.0.0')", (string) file_get_contents($file));
        $this->assertStringContainsString('// $server->allowHosts(\'example.com\');', (string) file_get_contents($file));
        $this->assertSame(0, $this->lint($file));

        $server = ServerLoader::load($file);
        $this->assertSame('BotSprig', $server->getName());
        $this->assertTrue($server->hasSessions());
        $this->assertSame([], (new \Webrium\Mcp\Inspector($server))->tools());
        $this->assertDirectoryExists($this->dir . '/storage/mcp/sessions');

        $this->assertSame(Command::FAILURE, $tester->execute(['--server' => $file]));
        $this->assertStringContainsString('already exists', $tester->getDisplay());
        $this->assertSame(Command::SUCCESS, $tester->execute(['--server' => $file, '--force' => true]));
    }

    public function testInstallWritesAllowedHosts(): void
    {
        $file = $this->dir . '/app/Mcp/server.php';
        $tester = new CommandTester(new InstallCommand());

        $this->assertSame(Command::SUCCESS, $tester->execute(['--server' => $file, '--host' => ['Example.com', 'api.example.com']]));
        $this->assertSame(0, $this->lint($file));
        $this->assertContains('api.example.com', ServerLoader::load($file)->getAllowedHosts());

        $this->assertSame(Command::FAILURE, $tester->execute(['--server' => $file, '--force' => true, '--host' => ["x'); evil();//"]]));
    }

    public function testInstallRefusesUnsafeNames(): void
    {
        $tester = new CommandTester(new InstallCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--server' => $this->dir . '/s.php', '--name' => "x'); evil();//"]));
    }

    public function testMakeToolCreatesADiscoverableClass(): void
    {
        $tester = new CommandTester(new MakeToolCommand());
        $status = $tester->execute([
            'name' => 'Bots/CreateBot',
            '--path' => $this->dir,
            '--namespace' => 'Generated\\Tools',
        ]);

        $file = $this->dir . '/Bots/CreateBot.php';
        $contents = (string) file_get_contents($file);

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('namespace Generated\\Tools\\Bots;', $contents);
        $this->assertStringContainsString('final class CreateBot', $contents);
        $this->assertStringContainsString("#[McpTool(name: 'create_bot')]", $contents);
        $this->assertSame(0, $this->lint($file));

        require_once $file;
        $tools = (new \Webrium\Mcp\Inspector(McpServer::create('Generated')->discover($this->dir)))->tools();
        $this->assertSame(['create_bot'], array_column($tools, 'name'));
    }

    public function testMakeToolAcceptsACustomToolName(): void
    {
        $tester = new CommandTester(new MakeToolCommand());
        $tester->execute(['name' => 'Ping', '--tool' => 'bots.ping', '--path' => $this->dir]);

        $this->assertStringContainsString("#[McpTool(name: 'bots.ping')]", (string) file_get_contents($this->dir . '/Ping.php'));
    }

    public function testMakeToolRejectsInvalidNamesAndExistingFiles(): void
    {
        $tester = new CommandTester(new MakeToolCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'bad-name', '--path' => $this->dir]));
        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Ok', '--tool' => 'has space', '--path' => $this->dir]));

        $this->assertSame(Command::SUCCESS, $tester->execute(['name' => 'Twice', '--path' => $this->dir]));
        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Twice', '--path' => $this->dir]));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function classNames(): iterable
    {
        yield ['CreateBot', 'create_bot'];
        yield ['HTTPServer', 'http_server'];
        yield ['Ping', 'ping'];
        yield ['Bot2Fa', 'bot2_fa'];
    }

    #[DataProvider('classNames')]
    public function testSnakeCase(string $class, string $expected): void
    {
        $this->assertSame($expected, MakeToolCommand::snake($class));
    }

    public function testListPrintsCapabilities(): void
    {
        $tester = new CommandTester(new ListCommand());
        $status = $tester->execute(['--server' => $this->fixtures . '/server.php']);
        $display = $tester->getDisplay();

        $this->assertSame(Command::SUCCESS, $status);
        $this->assertStringContainsString('Fixture Server 2.0.0', $display);
        $this->assertStringContainsString('Tools (2)', $display);
        $this->assertStringContainsString('greet', $display);
        $this->assertStringContainsString('ping (app://ping)', $display);
        $this->assertStringContainsString('bot (bots://{id})', $display);
        $this->assertStringContainsString('Prompts (1)', $display);
    }

    public function testListPrintsJson(): void
    {
        $tester = new CommandTester(new ListCommand());
        $tester->execute(['--server' => $this->fixtures . '/server-factory.php', '--json' => true]);
        $data = json_decode($tester->getDisplay(), true);

        $this->assertSame('Factory Server', $data['server']['name']);
        $this->assertSame(['ok'], array_column($data['tools'], 'name'));
        $this->assertSame([], $data['prompts']);
    }

    public function testListReportsAMissingServerFile(): void
    {
        $tester = new CommandTester(new ListCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--server' => $this->dir . '/missing.php']));
        $this->assertStringContainsString('was not found', $tester->getDisplay());
    }

    public function testServeAnswersOverStdio(): void
    {
        $inputFile = $this->dir . '/in.jsonl';
        $outputFile = $this->dir . '/out.jsonl';
        file_put_contents($inputFile, json_encode(Mcp::initializeMessage(), JSON_THROW_ON_ERROR) . "\n");

        $input = fopen($inputFile, 'rb');
        $output = fopen($outputFile, 'wb');
        $this->assertIsResource($input);
        $this->assertIsResource($output);

        $tester = new CommandTester(new ServeCommand($input, $output));
        $status = $tester->execute(['--server' => $this->fixtures . '/server.php']);
        $response = json_decode(trim((string) file_get_contents($outputFile)), true);

        $this->assertSame(0, $status);
        $this->assertSame('Fixture Server', $response['result']['serverInfo']['name']);
    }

    public function testServeReportsAnInvalidServerFile(): void
    {
        $tester = new CommandTester(new ServeCommand());

        $this->assertSame(Command::FAILURE, $tester->execute(['--server' => $this->fixtures . '/invalid-server.php']));
        $this->assertStringContainsString('must return an instance of', $tester->getDisplay());
    }

    public function testLoaderResolvesRelativePaths(): void
    {
        $this->assertSame('/abs/server.php', ServerLoader::absolute('/abs/server.php'));
        $this->assertSame('C:\\app\\server.php', ServerLoader::absolute('C:\\app\\server.php'));
        $this->assertSame(getcwd() . DIRECTORY_SEPARATOR . 'app/Mcp/server.php', ServerLoader::absolute('app/Mcp/server.php'));
    }

    public function testLoaderRejectsAnInvalidFile(): void
    {
        $this->expectException(ConfigurationException::class);

        ServerLoader::load($this->fixtures . '/invalid-server.php');
    }

    private function lint(string $file): int
    {
        exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $output, $code);

        return $code;
    }
}

<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Sicherheitsscan (#245, C10 Nr. 5): Befunde nie öffentlich, aktiv nur von Hand, nie «bestanden» ohne geprüfte Seite. */
final class ZapTest extends TestCase
{
    private const TARGET = 'https://beispiel-test.eduksx.ch';

    public function test_only_the_result_is_public(): void
    {
        $alert = fn (string $risk): array => ['pluginid' => '90001', 'riskcode' => $risk, 'name' => 'Geheimer Befund'];
        $rule = "90001\tIGNORE\tgeprüft, gewollt für die Startseite\n";
        foreach ([
            [[$alert('1')], '', 0, 'bestanden'], [[$alert('2')], '', 1, 'nicht bestanden'], [[$alert('3')], '', 1, 'nicht bestanden'],
            [[$alert('x')], '', 1, 'nicht bestanden'], [[$alert('2')], $rule, 0, 'bestanden'], [[], "90001\tIGNORE\t\n", 1, 'nicht bewertet'],
        ] as [$alerts, $rules, $code, $text]) {
            [$exit, $output] = $this->evaluate(['site' => [['@name' => self::TARGET, 'alerts' => $alerts]]], $rules);
            $this->assertSame($code, $exit, $output);
            $this->assertStringContainsString("ZAP-Lauf: {$text}", $output);
            $this->assertStringNotContainsString('Geheimer', $output);
            $this->assertStringNotContainsString('90001', $output);
        }
        foreach ([null, [], ['site' => []], ['site' => [['@name' => 'https://andere.example', 'alerts' => []]]]] as $report) {
            $this->assertSame(1, $this->evaluate($report, '')[0]);
        }
    }

    public function test_the_workflow_publishes_nothing_and_attacks_only_by_hand(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/.github/workflows/zap.yml');
        foreach (['upload-artifact', 'issues: write', 'secrets.', '--einzelheiten'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $source);
        }
        foreach (["ART: \${{ github.event_name == 'workflow_dispatch' && inputs.art || 'passiv' }}", '-I -j > /dev/null 2>&1', '-test\.eduksx\.ch\z'] as $required) {
            $this->assertStringContainsString($required, $source);
        }
    }

    /**
     * @param  array<string, mixed>|null  $report
     * @return array{0: int|null, 1: string}
     */
    private function evaluate(?array $report, string $rules): array
    {
        $files = [tempnam(sys_get_temp_dir(), 'zap'), tempnam(sys_get_temp_dir(), 'zap')];
        file_put_contents($files[0], $report === null ? '' : json_encode($report));
        file_put_contents($files[1], $rules);
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/.zap/bewerten.php', ...$files, self::TARGET, '--einzelheiten'], null, ['CI' => 'true']);
        $process->run();
        array_map('unlink', $files);

        return [$process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
    }
}

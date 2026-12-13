<?php

namespace Tests\Feature\Routing;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * deploy/sbin/softswitch-capture-guard: stops the SIP capture when the disk is
 * nearly full and starts it again at 1.5x the floor. Run here against stand-in
 * df/systemctl commands.
 */
class CaptureGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows' || ! is_executable('/bin/bash')) {
            $this->markTestSkipped('The guard script needs bash.');
        }
        $this->dir = sys_get_temp_dir().'/capture-guard-'.bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0777, true);
        mkdir("{$this->dir}/capture");
        file_put_contents("{$this->dir}/bin/df", "#!/bin/sh\necho 'Use%'\necho \"\$(cat '{$this->dir}/used')%\"\n");
        file_put_contents("{$this->dir}/bin/systemctl", "#!/bin/sh\necho \"\$*\" >> '{$this->dir}/calls'\n"
            ."case \"\$1\" in is-active) [ -e '{$this->dir}/running' ] ;; esac\n");
        file_put_contents("{$this->dir}/bin/logger", "#!/bin/sh\nexit 0\n");
        chmod("{$this->dir}/bin/df", 0755);
        chmod("{$this->dir}/bin/systemctl", 0755);
        chmod("{$this->dir}/bin/logger", 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
        parent::tearDown();
    }

    private function run_guard(int $usedPercent, bool $running, ?string $conf = null): array
    {
        file_put_contents("{$this->dir}/used", (string) $usedPercent);
        $running ? touch("{$this->dir}/running") : @unlink("{$this->dir}/running");
        @unlink("{$this->dir}/calls");
        file_put_contents("{$this->dir}/conf", $conf ?? '');
        $p = new Process(['/bin/bash', base_path('../deploy/sbin/softswitch-capture-guard')], null, [
            'PATH' => "{$this->dir}/bin:/usr/bin:/bin", 'SS_CAPTURE_DIR' => "{$this->dir}/capture", 'SS_CONF' => "{$this->dir}/conf",
        ]);
        $p->mustRun();

        return is_file("{$this->dir}/calls") ? array_values(array_filter(explode("\n", trim(file_get_contents("{$this->dir}/calls"))))) : [];
    }

    public function test_it_pauses_when_the_disk_is_nearly_full_and_resumes_once_there_is_room(): void
    {
        // Plenty of room: nothing happens.
        $this->assertSame([], $this->run_guard(50, true));
        $this->assertFileDoesNotExist("{$this->dir}/capture/.paused");

        // Under 10% free: the capture stops and leaves its marker.
        $this->assertContains('stop softswitch-capture.service', $this->run_guard(95, true));
        $this->assertFileExists("{$this->dir}/capture/.paused");

        // 12% free is above the floor but not above 1.5x (15%): still paused, not restarted.
        $this->assertNotContains('start softswitch-capture.service', $this->run_guard(88, false));
        $this->assertFileExists("{$this->dir}/capture/.paused");

        // 20% free: resumes and clears the marker.
        $this->assertContains('start softswitch-capture.service', $this->run_guard(80, false));
        $this->assertFileDoesNotExist("{$this->dir}/capture/.paused");
    }

    public function test_the_floor_can_be_changed_in_the_server_config(): void
    {
        $this->assertSame([], $this->run_guard(85, true));
        $this->assertContains('stop softswitch-capture.service', $this->run_guard(85, true, "SS_CAPTURE_MIN_FREE_PCT=20\n"));
    }
}

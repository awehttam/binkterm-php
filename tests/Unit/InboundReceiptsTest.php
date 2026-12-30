<?php

use BinktermPHP\Binkp\InboundReceipts;
use PHPUnit\Framework\TestCase;

final class InboundReceiptsTest extends TestCase
{
    private string $inbound;
    private InboundReceipts $receipts;

    protected function setUp(): void
    {
        $this->inbound = sys_get_temp_dir() . '/receipts-' . bin2hex(random_bytes(6));
        mkdir($this->inbound);
        $this->receipts = new InboundReceipts($this->inbound);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->inbound . '/.receipts/*') ?: [], glob($this->inbound . '/*') ?: []) as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        @rmdir($this->inbound . '/.receipts');
        rmdir($this->inbound);
    }

    public function testMatchesTheSendersFileAfterACollisionRename(): void
    {
        $this->receive('REPORT.ZIP', 'REPORT.ZIP', '999:1/2', 's1');
        $this->receive('REPORT_1.ZIP', 'REPORT.ZIP', '999:1/3', 's2');

        self::assertSame('REPORT_1.ZIP', $this->receipts->findAttachment($this->packet('999:1/3', 's2'), 'report.zip'));
    }

    public function testDoesNotMatchAnotherSystemsFile(): void
    {
        $this->receive('REPORT.ZIP', 'REPORT.ZIP', '999:1/2', 's1');

        self::assertNull($this->receipts->findAttachment($this->packet('999:1/3', 's2'), 'REPORT.ZIP'));
    }

    public function testMatchesAcrossSessionsOnlyWhenBothAreAuthenticated(): void
    {
        $this->receive('A.ZIP', 'A.ZIP', '999:1/2', 's1');
        $this->receive('B.ZIP', 'B.ZIP', '999:1/2', 's2', false);

        self::assertSame('A.ZIP', $this->receipts->findAttachment($this->packet('999:1/2', 's3'), 'A.ZIP'));
        self::assertNull($this->receipts->findAttachment($this->packet('999:1/2', 's3', false), 'A.ZIP'));
        self::assertNull($this->receipts->findAttachment($this->packet('999:1/2', 's3'), 'B.ZIP'));
        self::assertSame('B.ZIP', $this->receipts->findAttachment($this->packet('999:1/2', 's2', false), 'B.ZIP'));
    }

    public function testIgnoresAFileThatChangedSinceReceipt(): void
    {
        $this->receive('A.ZIP', 'A.ZIP', '999:1/2', 's1');
        file_put_contents($this->inbound . '/A.ZIP', 'replaced');

        self::assertNull($this->receipts->findAttachment($this->packet('999:1/2', 's1'), 'A.ZIP'));
    }

    public function testNeverMatchesMailOrFileEchoTraffic(): void
    {
        foreach (['0a1b2c3d.pkt', '0a1b2c3d.pkt.meta', '0a1b2c3d.mo0', 'AREA.TIC', 'ECHOED.ZIP'] as $name) {
            $this->receive($name, $name, '999:1/2', 's1');
        }
        file_put_contents($this->inbound . '/AREA.TIC', "Area TEST\r\nFile ECHOED.ZIP\r\n");

        foreach (['0a1b2c3d.pkt', '0a1b2c3d.pkt.meta', '0a1b2c3d.mo0', 'AREA.TIC', 'ECHOED.ZIP'] as $name) {
            self::assertNull($this->receipts->findAttachment($this->packet('999:1/2', 's1'), $name), $name);
        }
    }

    public function testTakesTheFileNameFromAPathInTheSubject(): void
    {
        $subjects = ['C:\\DIR\\FILE.EXT', 'C:FILE.EXT', '/dir/FILE.EXT', 'FILE.EXT'];

        foreach ($subjects as $subject) {
            self::assertSame('FILE.EXT', InboundReceipts::filenameFromSubject($subject), $subject);
        }
    }

    public function testPruneRemovesOnlyOldReceipts(): void
    {
        $this->receive('OLD.ZIP', 'OLD.ZIP', '999:1/2', 's1');
        touch(glob($this->inbound . '/.receipts/*.json')[0], time() - 3600);
        $this->receive('NEW.ZIP', 'NEW.ZIP', '999:1/2', 's1');

        $this->receipts->prune(60);

        self::assertNull($this->receipts->get('OLD.ZIP'));
        self::assertNotNull($this->receipts->get('NEW.ZIP'));
    }

    private function receive(string $local, string $original, string $peer, string $session, bool $secure = true): void
    {
        file_put_contents($this->inbound . '/' . $local, $local . $session);
        $this->receipts->record($local, $this->inbound . '/' . $local, $original, $peer, $secure, $session);
    }

    /** @return array<string,mixed> */
    private function packet(string $peer, string $session, bool $secure = true): array
    {
        return ['peer' => $peer, 'session' => $session, 'secure' => $secure];
    }
}

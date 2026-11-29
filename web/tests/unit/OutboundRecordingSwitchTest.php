<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/PrivacyService.php';

/**
 * Privacy -> "Record outbound calls": on by default (the behaviour before the
 * switch existed), and when it is off no MixMonitor line is generated at all.
 *
 * Upstream's own test for this asserts on AIPBX_REC_POLICY, its per-endpoint
 * recording policy, which this fork does not have; this is the same guarantee
 * expressed against the dialplan this fork actually writes.
 */
final class OutboundRecordingSwitchTest extends TestCase
{
    protected function setUp(): void
    {
        Fixtures::load();
        $_SESSION['csrf_token'] = 'rec';
    }

    protected function tearDown(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'privacy_record_outbound'");
    }

    private function outbound(): string
    {
        syncOutboundDialplan();
        return (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_outbound.conf');
    }

    public function testOnByDefaultAndNoMixMonitorWhenSwitchedOff(): void
    {
        getDB()->exec("DELETE FROM sys_settings WHERE setting_key = 'privacy_record_outbound'");
        $default = $this->outbound();
        $this->assertStringContainsString('MixMonitor(${REC_FILE})', $default);
        $this->assertStringContainsString('REC_FILE=/var/spool/asterisk/monitor/outbound_', $default);

        $res = PrivacyService::saveNotice(['csrf_token' => 'rec', 'notice_mode' => 'off', 'record_outbound' => '0']);
        $this->assertTrue($res['success'], $res['error'] ?? '');
        $off = $this->outbound();
        $this->assertStringNotContainsString('MixMonitor(', $off);
        $this->assertStringNotContainsString('REC_FILE=', $off);
        // The label stays so nothing jumps to a missing priority.
        $this->assertStringContainsString('n(norec),NoOp()', $off);

        $this->assertTrue(PrivacyService::saveNotice(['csrf_token' => 'rec', 'notice_mode' => 'off', 'record_outbound' => '1'])['success']);
        $this->assertStringContainsString('MixMonitor(${REC_FILE})', $this->outbound());
    }

    public function testACallerWithoutTheFieldLeavesItAlone(): void
    {
        setSystemSetting('privacy_record_outbound', '0');
        PrivacyService::saveNotice(['csrf_token' => 'rec', 'notice_mode' => 'off']);
        $this->assertSame('0', getSystemSetting('privacy_record_outbound', '1'));
    }

    public function testSaveNoticeRejectsAMissingCsrfToken(): void
    {
        $res = PrivacyService::saveNotice(['notice_mode' => 'off', 'record_outbound' => '0']);
        $this->assertFalse($res['success'], 'a POST with no csrf_token field must not be accepted');
    }
}

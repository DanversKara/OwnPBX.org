<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixtures.php';
require_once dirname(__DIR__, 2) . '/src/asterisk_sync.php';
require_once dirname(__DIR__, 2) . '/src/services/WebWidgetService.php';
require_once dirname(__DIR__, 2) . '/src/services/BillingRoleBridge.php';
require_once dirname(__DIR__, 2) . '/auth.php';

/**
 * Website call widget and call-back form (#14): validation, allowed
 * websites, one-time tokens, limits, the abuse log and the generated
 * PJSIP/dialplan.
 */
final class WebWidgetTest extends TestCase
{
    private const EXT = '7801';
    private const SITE = 'https://www.shop.example';

    private PDO $db;
    private int $routeId;

    protected function setUp(): void
    {
        Fixtures::load();
        $this->db = getDB();
        $this->cleanUp();
        putenv('PORTAL_DOMAIN=pbx.test.example');
        $this->db->prepare("INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, sip_password, is_active)
            VALUES ('widgettest', '', 'Widget Agent', 'w@example.com', 'user', ?, 'sip', ?, 1)")
            ->execute([self::EXT, 'W' . bin2hex(random_bytes(6))]);
        $this->routeId = (int) $this->db->query("SELECT id FROM pbx_outbound_routes WHERE route_name = 'Test Outbound'")->fetchColumn();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        putenv('PORTAL_DOMAIN');
    }

    private function cleanUp(): void
    {
        $this->db->exec('DELETE FROM pbx_web_widget_sessions');
        $this->db->exec('DELETE FROM pbx_web_widgets');
        $this->db->exec("DELETE FROM sys_users WHERE username = 'widgettest'");
    }

    private function form(array $over = []): array
    {
        return $over + [
            'name' => 'Sales website', 'number' => '7001', 'is_active' => 1,
            'dest_type' => 'extension', 'dest_id' => self::EXT,
            'allowed_origins' => "www.shop.example\n*.blog.example",
            'call_enabled' => 1, 'max_concurrent' => 2, 'max_call_seconds' => 600,
            'ip_hourly_limit' => 5, 'daily_limit' => 0, 'color' => '#ff0000', 'language' => 'tr',
        ];
    }

    private function widget(array $over = []): array
    {
        return WebWidgetService::getWidget(WebWidgetService::upsertWidget($this->form($over)));
    }

    private function token(array $res): string
    {
        $this->assertTrue($res['body']['success'], json_encode($res['body']));
        $this->assertMatchesRegularExpression('/^sip:w([0-9a-f]{32})@pbx\.test\.example$/', $res['body']['target']);
        return substr(explode('@', $res['body']['target'])[0], 5);
    }

    // ------------------------------------------------------------ validation

    public function testNewWidgetGetsPublicIdSecretAndPendingSync(): void
    {
        $w = $this->widget();
        $this->assertMatchesRegularExpression('/^w_[0-9a-f]{12}$/', $w['public_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $w['sip_secret']);
        $this->assertSame("www.shop.example\n*.blog.example", $w['allowed_origins']);
        $this->assertSame('#ff0000', $w['color']);
        $this->assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM sys_pending_sync WHERE domain = 'widgets'")->fetchColumn());
        $this->assertStringContainsString('/widget.js" data-widget="' . $w['public_id'] . '"', WebWidgetService::embedCode($w));
    }

    public function testValidationRejectsUnsafeOrIncompleteWidgets(): void
    {
        $cases = [
            'no origins' => ['allowed_origins' => ''],
            'bad origin' => ['allowed_origins' => 'exa mple.com'],
            'bad number' => ['number' => '70a1'],
            'unknown destination' => ['dest_id' => '99999'],
            'nothing on' => ['call_enabled' => 0, 'callback_enabled' => 0],
            'external without route' => ['dest_type' => 'external', 'external_number' => '05321234567', 'daily_limit' => 10],
            'external without daily limit' => ['dest_type' => 'external', 'external_number' => '05321234567', 'outbound_route_id' => 0],
            'callback without prefixes' => ['callback_enabled' => 1, 'daily_limit' => 10],
        ];
        $cases['external without daily limit']['outbound_route_id'] = $this->routeId;
        $cases['callback without prefixes']['outbound_route_id'] = $this->routeId;
        foreach ($cases as $label => $over) {
            try {
                WebWidgetService::validate($this->form($over));
                $this->fail("accepted: {$label}");
            } catch (\Exception $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }

        $this->widget();
        $this->expectException(\Exception::class);
        $this->widget(['name' => 'Second']);
    }

    public function testOriginParsingAndMatching(): void
    {
        $bad = [];
        $this->assertSame(
            ['www.example.com', '*.example.org', 'shop.example.net'],
            WebWidgetService::parseOrigins("https://www.example.com/contact\n*.example.org, shop.example.net:8443", $bad)
        );
        $this->assertSame([], $bad);
        WebWidgetService::parseOrigins('*  javascript:alert(1)', $bad);
        $this->assertCount(2, $bad);

        $w = $this->widget();
        $this->assertTrue(WebWidgetService::originAllowed($w, self::SITE));
        $this->assertTrue(WebWidgetService::originAllowed($w, 'https://news.blog.example'));
        $this->assertTrue(WebWidgetService::originAllowed($w, 'https://blog.example'));
        $this->assertTrue(WebWidgetService::originAllowed($w, 'https://pbx.test.example'), 'the portal (Try it)');
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://shop.example'));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://evilblog.example'));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'https://www.shop.example.evil.test'));
        $this->assertFalse(WebWidgetService::originAllowed($w, ''));
        $this->assertFalse(WebWidgetService::originAllowed($w, 'null'));
    }

    // ------------------------------------------------------------ calls

    public function testCallHandsOutOneTimeTokenThatTheDialplanSpendsOnce(): void
    {
        $w = $this->widget(['ask_name' => 1]);
        $res = WebWidgetService::requestCall($w['public_id'], self::SITE, '198.51.100.7', 'UA', "Ayşe \"<b>\nYılmaz|x");
        $token = $this->token($res);

        $body = $res['body'];
        $this->assertSame('widget-' . $w['id'], $body['user']);
        $this->assertSame($w['sip_secret'], $body['password']);
        $this->assertSame('sip:widget-' . $w['id'] . '@pbx.test.example', $body['uri']);
        $this->assertStringStartsWith('wss://pbx.test.example/', $body['ws_url']);
        $this->assertSame(600, $body['max_seconds']);

        $other = $this->widget(['name' => 'Other', 'number' => '7002']);
        $this->assertSame('DENY|bad_token', WebWidgetService::claim((int) $other['id'], $token), 'another widget');
        $this->assertSame('DENY|disabled', WebWidgetService::claim(999999, $token), 'no such widget');
        $this->assertSame('OK|Ayse b Yilmazx|www.shop.example', WebWidgetService::claim((int) $w['id'], $token));
        $this->assertSame('DENY|bad_token', WebWidgetService::claim((int) $w['id'], $token), 'spent');
        $this->assertSame('DENY|bad_token', WebWidgetService::claim((int) $w['id'], 'not-a-token'));

        $row = $this->db->query('SELECT * FROM pbx_web_widget_sessions')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('claimed', $row['result']);
        $this->assertNull($row['token']);
        $this->assertSame(self::SITE, $row['origin']);
        $this->assertSame(1, WebWidgetService::countedToday((int) $w['id']));
    }

    public function testClaimCarriesTheEmbeddingWebsite(): void
    {
        $w = $this->widget(['ask_name' => 1]);
        $token = $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '198.51.100.7', 'UA', 'Guest Name'));
        $this->assertSame('OK|Guest Name|www.shop.example', WebWidgetService::claim((int) $w['id'], $token));

        // A malformed stored origin never reaches the caller display: the
        // domain falls back to empty, i.e. exactly today's "(web)" display.
        $token2 = $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '198.51.100.7', 'UA', 'Guest Name'));
        $upd = $this->db->prepare('UPDATE pbx_web_widget_sessions SET origin = ? WHERE token = ?');
        $upd->execute(['not a host', $token2]);
        $this->assertSame('OK|Guest Name|', WebWidgetService::claim((int) $w['id'], $token2));

        $this->assertSame('karas.page', WebWidgetService::originDomain('https://karas.page/'));
        $this->assertSame('shop.example', WebWidgetService::originDomain('https://SHOP.example:8443/x?y=1'));
        $this->assertSame('', WebWidgetService::originDomain(''));
        $this->assertSame('', WebWidgetService::originDomain('null'));
        $this->assertSame('', WebWidgetService::originDomain('javascript:alert(1)'));
        $this->assertSame('', WebWidgetService::originDomain('https://exa mple.com'));
    }

    public function testExpiredTokenIsRefused(): void
    {
        $w = $this->widget();
        $token = $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '198.51.100.7', 'UA'));
        $this->db->exec('UPDATE pbx_web_widget_sessions SET created_at = NOW() - INTERVAL ' . (WebWidgetService::TOKEN_TTL + 5) . ' SECOND');
        $this->assertSame('DENY|expired', WebWidgetService::claim((int) $w['id'], $token));
    }

    public function testRefusalsAreLoggedAndLimitsHold(): void
    {
        $w = $this->widget(['daily_limit' => 1]);
        $pid = $w['public_id'];

        $this->assertSame(404, WebWidgetService::requestCall('w_doesnotexist1', self::SITE, '198.51.100.7', 'UA')['status']);
        $this->assertSame('denied_origin', WebWidgetService::requestCall($pid, 'https://evil.example', '198.51.100.7', 'UA')['body']['error']);

        // Daily limit: one call claimed, the next request is refused.
        $token = $this->token(WebWidgetService::requestCall($pid, self::SITE, '198.51.100.7', 'UA'));
        $this->assertStringStartsWith('OK|', WebWidgetService::claim((int) $w['id'], $token));
        $res = WebWidgetService::requestCall($pid, self::SITE, '198.51.100.8', 'UA');
        $this->assertSame(['429', 'limit_daily'], [(string) $res['status'], $res['body']['error']]);

        // A token handed out before the limit was reached cannot pass it either.
        $this->db->exec("UPDATE pbx_web_widgets SET daily_limit = 2 WHERE id = " . (int) $w['id']);
        $t2 = $this->token(WebWidgetService::requestCall($pid, self::SITE, '198.51.100.8', 'UA'));
        $t3 = $this->token(WebWidgetService::requestCall($pid, self::SITE, '198.51.100.8', 'UA'));
        $this->assertStringStartsWith('OK|', WebWidgetService::claim((int) $w['id'], $t2));
        $this->assertSame('DENY|limit_daily', WebWidgetService::claim((int) $w['id'], $t3));

        // Switched off: refused at once, also for a token already handed out.
        $this->db->exec("UPDATE pbx_web_widgets SET daily_limit = 0 WHERE id = " . (int) $w['id']);
        $t4 = $this->token(WebWidgetService::requestCall($pid, self::SITE, '198.51.100.9', 'UA'));
        $this->db->exec("UPDATE pbx_web_widgets SET is_active = 0 WHERE id = " . (int) $w['id']);
        $this->assertSame('DENY|disabled', WebWidgetService::claim((int) $w['id'], $t4));
        $this->assertSame('disabled', WebWidgetService::requestCall($pid, self::SITE, '198.51.100.9', 'UA')['body']['error']);

        $results = $this->db->query('SELECT result, COUNT(*) FROM pbx_web_widget_sessions GROUP BY result')->fetchAll(PDO::FETCH_KEY_PAIR);
        $this->assertSame(1, (int) $results['denied_origin']);
        $this->assertSame(2, (int) $results['limit_daily'], 'one refused request, one refused token');
        $this->assertSame(1, (int) $results['disabled']);
    }

    public function testPerIpHourlyLimit(): void
    {
        $w = $this->widget(['ip_hourly_limit' => 2]);
        $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '203.0.113.5', 'UA'));
        $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '203.0.113.5', 'UA'));
        $res = WebWidgetService::requestCall($w['public_id'], self::SITE, '203.0.113.5', 'UA');
        $this->assertSame(['429', 'rate_ip'], [(string) $res['status'], $res['body']['error']]);
        $this->token(WebWidgetService::requestCall($w['public_id'], self::SITE, '203.0.113.6', 'UA'));
        $this->assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM pbx_web_widget_sessions')->fetchColumn(), 'over-limit requests are not logged');
    }

    // ------------------------------------------------------------ call-back

    public function testCallbackOnlyCallsAllowedNumbers(): void
    {
        $w = $this->widget([
            'call_enabled' => 0, 'callback_enabled' => 1, 'callback_prefixes' => '05, 0212',
            'outbound_route_id' => $this->routeId, 'daily_limit' => 5,
        ]);
        $pid = $w['public_id'];

        $this->assertSame('disabled', WebWidgetService::requestCall($pid, self::SITE, '198.51.100.7', 'UA')['body']['error']);
        $this->assertSame('bad_number', WebWidgetService::requestCallback($pid, self::SITE, '198.51.100.7', 'UA', '0900 123 45 67')['body']['error']);
        $this->assertSame('bad_number', WebWidgetService::requestCallback($pid, self::SITE, '198.51.100.7', 'UA', '05')['body']['error']);
        $this->assertTrue(WebWidgetService::requestCallback($pid, self::SITE, '198.51.100.7', 'UA', '+0 532 123 45 67', 'Ali')['body']['success']);

        $row = $this->db->query("SELECT * FROM pbx_web_widget_sessions WHERE result = 'callback'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('05321234567', $row['caller_number']);
        $this->assertSame('callback', $row['kind']);
        $this->assertSame(1, WebWidgetService::countedToday((int) $w['id']));
    }

    // ------------------------------------------------------------ PBX config

    public function testDialplanGuardsTheRoutingBehindTheToken(): void
    {
        $w = $this->widget(['name' => "Sales, \"web\"\n", 'max_concurrent' => 3]);
        $id = (int) $w['id'];
        $conf = buildWidgetDialplan([$w]);

        $this->assertStringContainsString("[widget-{$id}]\nexten => _w.,1,", $conf);
        $this->assertStringContainsString("SHELL(/usr/local/bin/widget_claim.php {$id} \${FILTER(0-9a-f,\${EXTEN:1})})", $conf);
        $this->assertStringContainsString("Goto(widget-{$id}-route,s,1)", $conf);
        $this->assertStringContainsString("GROUP_COUNT(w{$id}@aipbx_widget)} > 3]?widget_busy", $conf);
        $this->assertStringContainsString('Set(TIMEOUT(absolute)=600)', $conf);
        $this->assertStringContainsString('Set(CDR(did)=7001)', $conf);
        $this->assertStringContainsString("Set(CDR(inbound_trunk)=widget-{$id})", $conf);
        // The caller name carries the website it came from.
        $this->assertStringContainsString('Set(WIDGET_NAME=${CUT(WIDGET_RES,|,2)})', $conf);
        $this->assertStringContainsString('Set(WIDGET_DOMAIN=${CUT(WIDGET_RES,|,3)})', $conf);
        $this->assertStringContainsString('Set(CALLERID(name)=${IF($["${WIDGET_NAME}" != ""]?${WIDGET_NAME} (web):', $conf);
        $this->assertStringContainsString('${IF($["${WIDGET_DOMAIN}" != ""]? (${WIDGET_DOMAIN}):)}', $conf);
        $this->assertStringContainsString('DIALPLAN_EXISTS(from-internal-pbx-ortak,' . self::EXT . ',1)}]?from-internal-pbx-ortak,' . self::EXT . ',1', $conf);
        $this->assertStringNotContainsString("Sales, \"web\"", $conf, 'name is cleaned for the dialplan');

        // The endpoint's context holds nothing but the token check.
        preg_match("/\[widget-{$id}\]\n(.*?)\n\n/s", $conf, $m);
        $this->assertSame(1, substr_count($m[1], 'exten =>'));
        $this->assertStringNotContainsString("[widget-{$id}-out]", $conf, 'no call-back contexts');

        $pjsip = buildWidgetPjsipConf([$w]);
        $this->assertStringContainsString("[widget-{$id}]\ntype=endpoint\ncontext=widget-{$id}\n", $pjsip);
        $this->assertStringContainsString("username=widget-{$id}\npassword={$w['sip_secret']}\n", $pjsip);
        $this->assertStringContainsString('webrtc=yes', $pjsip);
    }

    public function testExternalDestinationAndCallbackDialThroughTheRoute(): void
    {
        $w = $this->widget([
            'dest_type' => 'external', 'external_number' => '0532 111 22 33', 'outbound_route_id' => $this->routeId,
            'daily_limit' => 20, 'callback_enabled' => 1, 'callback_prefixes' => '05', 'callback_cid' => '02125550000',
        ]);
        $id = (int) $w['id'];
        $conf = buildWidgetDialplan([$w]);

        $this->assertStringContainsString("Set(CALLERID(num)=02125550000)\n same => n,Set(CDR(direction)=outbound)\n same => n,Goto(outbound-route-{$this->routeId},05321112233,1)", $conf);
        $this->assertStringContainsString("[widget-{$id}-out]", $conf);
        $this->assertStringContainsString("Set(__CID_EXTERNAL=02125550000)", $conf);
        $this->assertStringContainsString("Goto(outbound-route-{$this->routeId},\${EXTEN},1)", $conf);
        $this->assertStringContainsString("[widget-{$id}-callback]", $conf);
        // The call-back shows the website too.
        $this->assertStringContainsString('Set(CALLERID(name)=${IF($["${WIDGET_CB_NAME}" != ""]?${WIDGET_CB_NAME}:', $conf);
        $this->assertStringContainsString('${IF($["${WIDGET_CB_DOMAIN}" != ""]? (${WIDGET_CB_DOMAIN}):)}', $conf);
    }

    public function testSyncWritesOnlyActiveWidgets(): void
    {
        $on = $this->widget();
        $off = $this->widget(['number' => '7002', 'is_active' => 0]);
        syncWidgets();

        $pjsip = (string) file_get_contents(ASTERISK_PBX_DIR . '/pjsip_widgets.conf');
        $dialplan = (string) file_get_contents(ASTERISK_PBX_DIR . '/extensions_widgets.conf');
        $this->assertStringContainsString('[widget-' . $on['id'] . ']', $pjsip);
        $this->assertStringNotContainsString('[widget-' . $off['id'] . ']', $pjsip);
        $this->assertStringNotContainsString('[widget-' . $off['id'] . ']', $dialplan);
    }

    public function testPublicConfigHasNoSecrets(): void
    {
        $cfg = WebWidgetService::publicConfig($this->widget());
        $this->assertSame(['call', 'callback', 'button_text', 'color', 'position', 'language', 'ask_name', 'layout', 'controls', 'max_seconds', 'jssip'], array_keys($cfg));
        $this->assertSame('https://pbx.test.example/assets/js/jssip.min.js', $cfg['jssip']);
    }

    public function testLayoutAndControlsAreCleanedAndSaved(): void
    {
        $w = $this->widget([
            'layout_mode' => 'inline', 'layout_offset_x' => '9999', 'layout_shape' => 'evil',
            'layout_show_icon' => '0', 'layout_text_color' => 'red;}', 'layout_title' => '<b>Hi</b>',
            'ctl_mute' => '0', 'ctl_hold' => '1', 'ctl_keypad_keys' => 'all', 'ctl_name' => 'required',
        ]);
        $layout = WebWidgetService::layout($w);
        $this->assertSame('inline', $layout['mode']);
        $this->assertSame(400, $layout['offset_x']);
        $this->assertSame('pill', $layout['shape']);
        $this->assertFalse($layout['show_icon']);
        $this->assertSame('#ffffff', $layout['text_color']);
        $this->assertStringNotContainsString('<', $layout['title']);
        $controls = WebWidgetService::controls($w);
        $this->assertFalse($controls['mute']);
        $this->assertTrue($controls['hold']);
        $this->assertSame('all', $controls['keypad_keys']);
        $this->assertSame('required', $controls['name']);
        $this->assertSame(1, (int) $w['ask_name']);
        // In the page: the code carries the box the widget goes in.
        $this->assertStringContainsString('<div id="ownpbx-call-' . $w['public_id'] . '"></div>', WebWidgetService::embedCode($w));
        // A widget saved before the builder existed gets the defaults (and its old name setting).
        $this->assertSame('floating', WebWidgetService::layout(['layout_json' => null])['mode']);
        $this->assertSame('optional', WebWidgetService::controls(['controls_json' => null, 'ask_name' => 1])['name']);
    }

    public function testVisitorLegCannotTransfer(): void
    {
        $w = $this->widget();
        $pjsip = buildWidgetPjsipConf([$w]);
        $dialplan = buildWidgetDialplan([$w]);
        $this->assertStringContainsString('allow_transfer=no', $pjsip);
        $this->assertStringContainsString('send_connected_line=no', $pjsip);
        $this->assertStringContainsString('trust_id_inbound=no', $pjsip);
        $this->assertStringContainsString('Set(__AIPBX_WIDGET=1)', $dialplan);
        $this->assertStringContainsString('Set(TRANSFER_CONTEXT=widget-no-transfer)', $dialplan);
        // Everywhere else a caller may transfer, but not a widget's visitor.
        $this->assertSame('${IF($["${AIPBX_WIDGET}" = "1"]?:T)}', callerXferOpt());
    }

    // ------------------------------------------------- what a plan subscriber may build

    /** Signs in a billing-scoped plan user on $ext and returns their id. */
    private function asSubscriber(string $ext): int
    {
        $this->db->prepare(
            "INSERT INTO sys_users (username, password_hash, full_name, email, role, extension, extension_type, is_active)
             VALUES (?, '', 'Plan user', ?, 'user', ?, 'sip', 1)
             ON DUPLICATE KEY UPDATE role = 'user', extension = VALUES(extension), is_active = 1"
        )->execute(['zz_sub_' . $ext, "zzsub{$ext}@example.com", $ext]);
        $id = (int) $this->db->query("SELECT id FROM sys_users WHERE username = 'zz_sub_{$ext}'")->fetchColumn();

        $_SESSION['user_id'] = $id;
        $_SESSION['user_role'] = 'user';
        BillingRoleBridge::resetCache();
        $prop = (new ReflectionClass('BillingRoleBridge'))->getProperty('planFeatures');
        $prop->setAccessible(true);
        $cache = $prop->getValue();
        $cache[$id] = ['web_widgets', 'business_cards'];
        $prop->setValue(null, $cache);
        return $id;
    }

    /** Runs the validation that decides what a widget may point at. */
    private function validateWidget(array $data): void
    {
        $m = (new ReflectionClass('WebWidgetService'))->getMethod('validate');
        $m->setAccessible(true);
        $m->invoke(null, array_merge([
            'name' => 'plan widget', 'number' => '8791', 'is_active' => '1', 'call_enabled' => '1',
            'allowed_origins' => self::SITE, 'daily_limit' => '99999',
        ], $data));
    }

    /**
     * A plan subscriber's widget must not be able to reach an outside line.
     *
     * Widgets were admin-only until 1.75.90, when a billing plan could start handing them
     * to subscribers. An administrator dialling the PSTN through their own trunks is
     * ordinary; a reseller's customer doing it on the HOST's trunks is toll fraud with a web
     * page attached. Two routes out exist and both are shut: dest_type 'external' dials a
     * number the creator picks, and call-back has the PBX dial a number the VISITOR types.
     *
     * The existing daily cap is not an answer to this, because the creator sets it.
     */
    public function testASubscribersWidgetCannotReachAnOutsideLine(): void
    {
        $this->asSubscriber('7881');
        try {
            foreach ([
                'an external destination' => ['dest_type' => 'external', 'external_number' => '+19005551234', 'outbound_route_id' => (string) $this->routeId],
                'call-back' => ['dest_type' => 'extension', 'dest_id' => '7881', 'callback_enabled' => '1', 'callback_prefixes' => '+1,0', 'outbound_route_id' => (string) $this->routeId],
            ] as $what => $data) {
                $refused = false;
                try {
                    $this->validateWidget($data);
                } catch (\Throwable $e) {
                    $refused = true;
                }
                $this->assertTrue($refused, "A plan subscriber must not be able to build a widget with {$what}.");
            }
        } finally {
            $this->signOut();
        }
    }

    /**
     * And it may only ring something of their own.
     *
     * A widget is a public web page. Pointing one at a destination belonging to another
     * account would make a stranger's call ring on somebody else's phone, from a page the
     * creator controls.
     */
    public function testASubscribersWidgetMayOnlyRingWhatTheyOwn(): void
    {
        $this->asSubscriber('7881');
        try {
            // Their own extension is fine - if this fails the rule is too tight and a plan
            // user cannot build any widget at all.
            $this->validateWidget(['dest_type' => 'extension', 'dest_id' => '7881']);
            $this->assertTrue(true);

            $refused = false;
            try {
                $this->validateWidget(['dest_type' => 'extension', 'dest_id' => self::EXT]);
            } catch (\Throwable $e) {
                $refused = true;
            }
            $this->assertTrue($refused, "Another account's extension must be refused.");
        } finally {
            $this->signOut();
        }
    }

    /**
     * A queue is referred to by its name, not its row id.
     *
     * QueueModule hands out queue_name as the destination id while every other module hands
     * out the numeric primary key. The ownership check used to look every type up by id, so
     * "support" was cast to 0, matched no row, and a subscriber was refused a queue that was
     * genuinely theirs. Nothing failed loudly - the queue simply never worked.
     */
    public function testASubscribersOwnQueueIsRecognisedByItsName(): void
    {
        $columns = $this->db->query("SHOW COLUMNS FROM pbx_queues")->fetchAll(\PDO::FETCH_COLUMN);
        if (!in_array('owner_extension', $columns, true)) {
            $this->markTestSkipped('pbx_queues has no owner_extension column (billing plugin not installed).');
        }

        $this->db->exec("DELETE FROM pbx_queues WHERE queue_name LIKE 'wwt_q_%'");
        $add = function (string $name, ?string $owner): void {
            $this->db->prepare("INSERT INTO pbx_queues (queue_name, title, owner_extension, is_active) VALUES (?,?,?,1)")
                ->execute([$name, $name, $owner]);
        };
        $add('wwt_q_mine', '7881');
        $add('wwt_q_theirs', '7882');

        $this->asSubscriber('7881');
        try {
            $this->validateWidget(['dest_type' => 'queue', 'dest_id' => 'wwt_q_mine']);
            $this->assertTrue(true, 'A queue the subscriber owns must be accepted.');

            $refused = false;
            try {
                $this->validateWidget(['dest_type' => 'queue', 'dest_id' => 'wwt_q_theirs']);
            } catch (\Throwable $e) {
                $refused = true;
            }
            $this->assertTrue($refused, "Another account's queue must be refused.");
        } finally {
            $this->signOut();
            $this->db->exec("DELETE FROM pbx_queues WHERE queue_name LIKE 'wwt_q_%'");
        }
    }

    /**
     * What the form offers and what the save accepts must be the same set.
     *
     * The widgets page renders a subscriber's destination options itself, because the shared
     * destinations endpoint needs module permissions a plan does not grant. Two lists built
     * from the same rule can still drift apart; an option offered and then refused on save
     * reads as a bug, so each one is put back through the check that decides.
     */
    public function testEveryOfferedDestinationSurvivesTheSaveCheck(): void
    {
        $this->asSubscriber('7881');
        try {
            $offered = WebWidgetService::ownedDestinationOptions();
            $this->assertIsArray($offered);
            $this->assertArrayNotHasKey('external', $offered, 'An outside line is never offered to a plan.');

            foreach ($offered as $type => $list) {
                foreach ($list as $option) {
                    $this->validateWidget(['dest_type' => (string) $type, 'dest_id' => (string) $option['id']]);
                }
            }
            $this->assertTrue(true);
        } finally {
            $this->signOut();
        }
    }

    /** None of it applies to an administrator, who could already dial anything. */
    public function testAnAdministratorIsUnaffected(): void
    {
        $_SESSION['user_id'] = (int) $this->db->query(
            "SELECT id FROM sys_users WHERE role = 'admin' AND is_active = 1 ORDER BY id LIMIT 1"
        )->fetchColumn();
        $_SESSION['user_role'] = 'admin';
        BillingRoleBridge::resetCache();
        try {
            $this->assertFalse(BillingRoleBridge::isBillingScoped());
            $this->validateWidget(['dest_type' => 'external', 'external_number' => '+15551234567', 'outbound_route_id' => (string) $this->routeId]);
            $this->validateWidget(['dest_type' => 'extension', 'dest_id' => self::EXT]);
            $this->assertTrue(true);
        } finally {
            $this->signOut();
        }
    }

    private function signOut(): void
    {
        unset($_SESSION['user_id'], $_SESSION['user_role']);
        BillingRoleBridge::resetCache();
        $this->db->exec("DELETE FROM sys_users WHERE username LIKE 'zz_sub_%'");
    }
}

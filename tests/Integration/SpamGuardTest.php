<?php

use Everblock\Tools\ContactForm\SpamGuard;
use PHPUnit\Framework\TestCase;

final class SpamGuardTest extends TestCase
{
    /** @var int */
    private $now = 1800000000;

    /** @var array<string, string> */
    private $settings = [];

    protected function setUp(): void
    {
        everblock_test_reset();
        PrestaShopLogger::$logs = [];
        $this->now = 1800000000;
        $this->settings = [
            'EVERBLOCK_FORM_HONEYPOT' => '1',
            'EVERBLOCK_FORM_MIN_DELAY' => '0',
            'EVERBLOCK_FORM_MIN_DELAY_SECONDS' => '3',
            'EVERBLOCK_FORM_RATE_LIMIT' => '0',
            'EVERBLOCK_FORM_RATE_LIMIT_MAX' => '5',
            'EVERBLOCK_FORM_RATE_LIMIT_WINDOW' => '600',
        ];
    }

    private function guard(?\Doctrine\DBAL\Connection $connection = null, string $prefix = 'ps_'): SpamGuard
    {
        return new SpamGuard(
            $connection ?? everblock_test_connection(),
            $prefix,
            fn (string $key): string => $this->settings[$key] ?? '',
            fn (): int => $this->now
        );
    }

    public function testHoneypotFilledIsTrap(): void
    {
        $this->assertSame('trap', $this->guard()->check(['ever_website' => 'http://spam.example', 'name' => 'x'], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['ever_website' => '', 'name' => 'x'], '1.2.3.4'));
    }

    public function testHoneypotIgnoredWhenDisabled(): void
    {
        $this->settings['EVERBLOCK_FORM_HONEYPOT'] = '0';

        $this->assertSame('ok', $this->guard()->check(['ever_website' => 'http://spam.example'], '1.2.3.4'));
    }

    public function testTooFastWithValidTimestamp(): void
    {
        $this->settings['EVERBLOCK_FORM_MIN_DELAY'] = '1';
        $field = $this->guard()->timestampField($this->now);

        $this->now += 2;
        $this->assertSame('too_fast', $this->guard()->check(['everform_ts' => $field], '1.2.3.4'));

        $this->now += 1;
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => $field], '1.2.3.4'));

        // A validly signed timestamp from the future (clock skew) is ignored.
        $this->now -= 3 + 10;
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => $field], '1.2.3.4'));
        $this->now += 3 + 10;

        // A page cached long ago is never rejected for being old.
        $this->now += 86400 * 30;
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => $field], '1.2.3.4'));
    }

    public function testDelayCheckIgnoredWhenDisabled(): void
    {
        $field = $this->guard()->timestampField($this->now);

        $this->assertSame('ok', $this->guard()->check(['everform_ts' => $field], '1.2.3.4'));
    }

    public function testMissingOrForgedTimestampIsAccepted(): void
    {
        $this->settings['EVERBLOCK_FORM_MIN_DELAY'] = '1';
        $field = $this->guard()->timestampField($this->now);
        [$ts, $signature] = explode('::', $field);

        $this->assertSame('ok', $this->guard()->check([], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => ''], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => 'garbage'], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => $this->now . '::' . str_repeat('0', 64)], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => ($this->now - 100) . '::' . $signature], '1.2.3.4'));
        $this->assertSame('ok', $this->guard()->check(['everform_ts' => ['a']], '1.2.3.4'));
        $this->assertSame($this->now . '::' . $signature, $field);
        $this->assertSame((string) $this->now, $ts);
    }

    /** A submission that passes every validation: checked, then counted. */
    private function accept(SpamGuard $guard, string $ip): string
    {
        $verdict = $guard->check([], $ip);
        if ($verdict === 'ok') {
            $guard->registerHit($ip);
        }

        return $verdict;
    }

    public function testRateLimitBlocksAfterMaxThenResetsAfterWindow(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard = $this->guard();

        for ($i = 1; $i <= 5; ++$i) {
            $this->assertSame('ok', $this->accept($guard, '1.2.3.4'), 'hit ' . $i);
        }
        $this->assertSame('rate_limited', $this->accept($guard, '1.2.3.4'));
        $this->assertSame('ok', $this->accept($guard, '5.6.7.8'), 'another IP has its own counter');

        $this->now += 599;
        $this->assertSame('rate_limited', $this->accept($guard, '1.2.3.4'));

        $this->now += 2;
        $this->assertSame('ok', $this->accept($guard, '1.2.3.4'), 'new window');
        $this->assertSame(1, (int) everblock_test_connection()->fetchOne(
            'SELECT hits FROM ps_everblock_form_throttle WHERE ip_hash = ?',
            [$guard->ipHash('1.2.3.4')]
        ));
    }

    public function testCheckAloneNeverCounts(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard = $this->guard();

        for ($i = 0; $i < 20; ++$i) {
            $this->assertSame('ok', $guard->check([], '1.2.3.4'));
        }
        $this->assertSame(0, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_throttle'));
    }

    public function testRegisterHitDoesNothingWhenDisabledOrIpUnknown(): void
    {
        $guard = $this->guard();
        $guard->registerHit('1.2.3.4');
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard->registerHit('');

        $this->assertSame(0, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_throttle'));
    }

    public function testRateLimitStoresOnlyAKeyedHashOfTheIp(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard = $this->guard();
        $this->accept($guard, '1.2.3.4');

        $stored = everblock_test_connection()->fetchFirstColumn('SELECT ip_hash FROM ps_everblock_form_throttle');
        $this->assertSame([$guard->ipHash('1.2.3.4')], $stored);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $stored[0]);
        $this->assertNotSame(hash('sha256', '1.2.3.4'), $stored[0]);
    }

    public function testEmptyIpIsNotRateLimited(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard = $this->guard();

        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame('ok', $this->accept($guard, ''));
        }
        $this->assertSame(0, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_throttle'));
    }

    public function testRejectedSubmissionsDoNotCountForRateLimit(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $this->settings['EVERBLOCK_FORM_MIN_DELAY'] = '1';
        $guard = $this->guard();
        $field = $guard->timestampField($this->now);

        // Refused by the guard, or refused later by the controller (consent, upload): never registered.
        $this->assertSame('trap', $guard->check(['ever_website' => 'spam'], '1.2.3.4'));
        $this->assertSame('too_fast', $guard->check(['everform_ts' => $field], '1.2.3.4'));
        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame('ok', $guard->check([], '1.2.3.4'));
        }

        $this->assertSame(0, (int) everblock_test_connection()->fetchOne('SELECT COUNT(*) FROM ps_everblock_form_throttle'));
    }

    public function testLegacyPostWithoutTechnicalFieldsIsAccepted(): void
    {
        foreach (['HONEYPOT', 'MIN_DELAY', 'RATE_LIMIT'] as $name) {
            $this->settings['EVERBLOCK_FORM_' . $name] = '1';
        }

        $this->assertSame('ok', $this->guard()->check(['name' => 'Jean', 'message' => 'Bonjour', 'token' => 't'], '1.2.3.4'));
    }

    public function testMissingThrottleTableFailsOpenAndLogsOncePerRequest(): void
    {
        $this->settings['EVERBLOCK_FORM_RATE_LIMIT'] = '1';
        $guard = $this->guard(null, 'nope_');

        for ($i = 0; $i < 10; ++$i) {
            $this->assertSame('ok', $this->accept($guard, '1.2.3.4'));
        }
        $this->assertCount(1, PrestaShopLogger::$logs);
        $this->assertSame(3, PrestaShopLogger::$logs[0][1]);
    }

    public function testPurgeRemovesExpiredWindows(): void
    {
        $connection = everblock_test_connection();
        $connection->insert('ps_everblock_form_throttle', ['ip_hash' => str_repeat('a', 64), 'hits' => 3, 'window_start' => $this->now - 601]);
        $connection->insert('ps_everblock_form_throttle', ['ip_hash' => str_repeat('b', 64), 'hits' => 3, 'window_start' => $this->now - 100]);

        $this->assertSame(1, $this->guard()->purge($this->now));
        $this->assertSame([str_repeat('b', 64)], $connection->fetchFirstColumn('SELECT ip_hash FROM ps_everblock_form_throttle'));
    }
}

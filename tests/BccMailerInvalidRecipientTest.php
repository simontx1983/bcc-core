<?php

declare(strict_types=1);

namespace BCC\Core\Tests\BccMailerInvalidRecipient {

    use BCC\Core\Log\Logger;
    use BCC\Core\Mail\BccMailer;
    use BCC\Core\Observability\DegradationMetrics;
    use PHPUnit\Framework\Attributes\CoversClass;
    use PHPUnit\Framework\Attributes\PreserveGlobalState;
    use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
    use PHPUnit\Framework\TestCase;
    use ReflectionProperty;

    /**
     * S-074: BccMailer::send() returned false for an invalid recipient with no
     * trace at all. It now logs a warning (event name only, never the
     * address). It stays out of DegradationMetrics: a bad address is user
     * input, not an unhealthy mail stack.
     */
    #[CoversClass(BccMailer::class)]
    #[RunTestsInSeparateProcesses]
    #[PreserveGlobalState(false)]
    final class BccMailerInvalidRecipientTest extends TestCase
    {
        private string $logFile = '';

        /** @var array<string, mixed> */
        private array $saved = [];

        protected function setUp(): void
        {
            parent::setUp();
            // Guarded stubs with the real semantics, only for what the invalid-recipient path touches.
            if (!function_exists('is_email')) {
                eval('function is_email($e) { return is_string($e) && filter_var($e, FILTER_VALIDATE_EMAIL) !== false ? $e : false; }');
            }
            // DegradationMetrics counts through transients; a store makes the counter observable. Separate
            // process, so these are the functions in use and not some earlier test's.
            $GLOBALS['__bccmailer'] = ['transients' => [], 'mail_ok' => false];
            if (!function_exists('get_transient')) {
                eval('function get_transient($k) { return $GLOBALS["__bccmailer"]["transients"][$k] ?? false; }');
            }
            if (!function_exists('set_transient')) {
                eval('function set_transient($k, $v, $ttl = 0) { $GLOBALS["__bccmailer"]["transients"][$k] = $v; return true; }');
            }
            if (!function_exists('get_option')) {
                eval('function get_option($k, $d = false) { return $d; }');
            }
            if (!function_exists('get_bloginfo')) {
                eval('function get_bloginfo($k = "") { return "BCC"; }');
            }
            if (!function_exists('wp_mail')) {
                eval('function wp_mail($to, $subject, $body, $headers = []) { return $GLOBALS["__bccmailer"]["mail_ok"]; }');
            }
            if (!function_exists('wp_json_encode')) {
                eval('function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }');
            }

            $this->logFile = (string) tempnam(sys_get_temp_dir(), 'bccmailer');
            foreach (['initialised', 'log_file'] as $name) {
                $p = new ReflectionProperty(Logger::class, $name);
                $p->setAccessible(true);
                $this->saved[$name] = $p->getValue();
            }
            $this->setLogger(true, $this->logFile);
        }

        protected function tearDown(): void
        {
            $this->setLogger((bool) $this->saved['initialised'], $this->saved['log_file']);
            if ($this->logFile !== '' && file_exists($this->logFile)) {
                @unlink($this->logFile);
            }
            parent::tearDown();
        }

        /** @param mixed $file */
        private function setLogger(bool $initialised, $file): void
        {
            $a = new ReflectionProperty(Logger::class, 'initialised');
            $a->setAccessible(true);
            $a->setValue(null, $initialised);
            $b = new ReflectionProperty(Logger::class, 'log_file');
            $b->setAccessible(true);
            $b->setValue(null, $file);
        }

        private function logged(): string
        {
            return (string) file_get_contents($this->logFile);
        }

        public function testAnInvalidRecipientIsLoggedWithoutTheAddress(): void
        {
            self::assertFalse(BccMailer::send('not-an-address@@x', 'subject', '<p>body</p>', 'verify_email_send_failed'));

            $log = $this->logged();
            self::assertStringContainsString('WARNING', $log);
            self::assertStringContainsString('invalid recipient', $log);
            self::assertStringContainsString('verify_email_send_failed', $log);
            self::assertStringNotContainsString('not-an-address', $log, 'the address never goes in the log');
        }

        /** ⭐ A bad address is user input, not an unhealthy mail stack: it must not count toward the P1 alert. */
        public function testAnInvalidRecipientIsNotRecordedAsADegradationMetric(): void
        {
            BccMailer::send('not-an-address@@x', 'subject', '<p>body</p>', 'verify_email_send_failed');
            BccMailer::send('', 'subject', '<p>body</p>', 'verify_email_send_failed');

            self::assertSame(0, DegradationMetrics::readEvent('auth_mail', 'verify_email_send_failed', time()));
            self::assertSame([], $GLOBALS['__bccmailer']['transients'], 'nothing was counted for any event');
        }

        /** Positive control for the test above: a real send failure IS counted, so the counter is observable here. */
        public function testAFailedSendToAValidAddressIsRecorded(): void
        {
            BccMailer::send('person@example.test', 'subject', '<p>body</p>', 'verify_email_send_failed');

            self::assertSame(1, DegradationMetrics::readEvent('auth_mail', 'verify_email_send_failed', time()));
        }

        public function testAnEmptyRecipientIsLogged(): void
        {
            self::assertFalse(BccMailer::send('', 'subject', '<p>body</p>', 'welcome_email_send_failed'));

            self::assertStringContainsString('welcome_email_send_failed', $this->logged());
        }
    }
}

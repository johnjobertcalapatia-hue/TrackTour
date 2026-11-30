<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Tests\TestCase;

/**
 * MAIL_MAILER=brevo sends through Brevo's HTTPS API, for hosts that block
 * outbound SMTP (Railway Hobby plan).
 */
class BrevoMailerTest extends TestCase
{
    public function test_the_brevo_mailer_uses_the_brevo_https_api_with_the_configured_key(): void
    {
        config(['services.brevo.key' => 'test-brevo-key']);

        $transport = Mail::mailer('brevo')->getSymfonyTransport();

        $this->assertInstanceOf(BrevoApiTransport::class, $transport);
        $this->assertSame('brevo+api://api.brevo.com', (string) $transport);

        $key = (new \ReflectionProperty(BrevoApiTransport::class, 'key'))->getValue($transport);
        $this->assertSame('test-brevo-key', $key);
    }

    public function test_mail_mailer_brevo_makes_it_the_default_mailer(): void
    {
        config(['mail.default' => 'brevo', 'services.brevo.key' => 'test-brevo-key']);

        $this->assertInstanceOf(BrevoApiTransport::class, Mail::mailer()->getSymfonyTransport());
    }
}

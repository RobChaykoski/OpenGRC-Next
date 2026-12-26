<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MailPlaceholderConfigTest extends TestCase
{
    #[Test]
    public function the_seeded_mailtrap_placeholder_is_not_treated_as_real_smtp(): void
    {
        $this->assertTrue(AppServiceProvider::isSeededPlaceholderMailer('smtp.mailtrap.io', 'username'));
        $this->assertFalse(AppServiceProvider::isSeededPlaceholderMailer('smtp.example.com', 'opengrc'));
        $this->assertFalse(AppServiceProvider::isSeededPlaceholderMailer('smtp.mailtrap.io', 'real-user'));
        $this->assertFalse(AppServiceProvider::isSeededPlaceholderMailer(null, 'username'));
    }
}

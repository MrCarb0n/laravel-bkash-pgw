<?php

namespace Tiash\LaravelBkash\Tests\Unit;

use Tiash\LaravelBkash\Console\InstallCommand;
use Tiash\LaravelBkash\Tests\TestCase;

class InstallCommandTest extends TestCase
{
    public function test_checklist_mentions_required_webhook_topic_arn(): void
    {
        $this->artisan(InstallCommand::class)
            ->expectsOutputToContain('BKASH_WEBHOOK_TOPIC_ARN')
            ->assertExitCode(0);
    }
}

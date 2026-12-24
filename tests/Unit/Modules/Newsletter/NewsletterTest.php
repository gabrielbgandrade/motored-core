<?php
namespace Motored\Core\Tests\Unit\Modules\Newsletter;
use Brain\Monkey\Functions;
use Motored\Core\Modules\Newsletter\Service;
use Motored\Core\Modules\Newsletter\NewsletterModule;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class NewsletterTest extends TestCase {
	public function test_normalization_preserves_aliases_and_rejects_repair(): void {
		Functions\when('is_email')->alias(static fn($email)=>filter_var($email,FILTER_VALIDATE_EMAIL));
		Functions\when('sanitize_email')->returnArg();
		$this->assertSame('a.b+alias@example.org',Service::normalize(' A.B+Alias@example.org '));
		$this->assertSame('',Service::normalize('a @example.org'));
		$this->assertFalse(Service::apply('confirm.1.invalid'));
	}
	public function test_module_is_available_without_autoloading_data(): void {
		$module = new NewsletterModule();
		$this->assertSame('newsletter',$module->id());
		$this->assertTrue($module->should_load(new Context()));
		$this->assertFalse(Options::autoload('newsletter'));
	}
}

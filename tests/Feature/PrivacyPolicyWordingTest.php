<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The Privacy Policy matches what the platform does (owner's approval, 2026-12-29). */
class PrivacyPolicyWordingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_policy_says_what_is_kept_and_what_is_switched_off(): void
    {
        // No number of days while the clean-ups are paused (owner, 2026-12-29).
        $this->get(route('policy.show'))->assertOk()
            ->assertSee('the pages set no cookie', false)
            ->assertSee('a random code that changes every week', false)
            ->assertSee('are hidden before a question is stored', false)
            ->assertSee('They are switched off.', false)
            ->assertSee('belong to the company, not to one member', false)
            ->assertDontSee('salted hash')
            ->assertDontSee('Anthropic Claude');

        $this->assertDoesNotMatchRegularExpression('/\d+ (days|months|years)/', (string) file_get_contents(resource_path('markdown/policy.md')));
    }
}

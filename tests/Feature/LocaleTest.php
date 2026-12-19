<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_swahili_validation_and_messages_follow_accept_language(): void
    {
        $this->withHeader('Accept-Language', 'sw')
            ->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertHeader('Content-Language', 'sw')
            ->assertJsonPath('message', 'Taarifa ulizoweka si sahihi.')
            ->assertJsonPath('errors.password.0', 'Nenosiri inahitajika.');
    }

    public function test_english_is_the_default(): void
    {
        $this->postJson('/api/v1/auth/login', [])
            ->assertStatus(422)
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('message', 'The given data was invalid.');
    }

    public function test_messages_thrown_in_english_are_translated(): void
    {
        $this->withHeader('Accept-Language', 'sw')
            ->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
            ->assertStatus(401)
            ->assertJsonPath('message', 'Taarifa za kuingia si sahihi.');
    }
}

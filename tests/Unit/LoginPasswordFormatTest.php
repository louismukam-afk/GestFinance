<?php

namespace Tests\Unit;

use App\Http\Controllers\Auth\LoginController;
use Illuminate\Http\Request;
use Mockery;
use Tests\TestCase;

class LoginPasswordFormatTest extends TestCase
{
    public function test_invalid_hash_format_results_in_failed_login(): void
    {
        $guard = Mockery::mock();
        $guard->shouldReceive('attempt')->once()->andThrow(new \RuntimeException('This password does not use the Bcrypt algorithm.'));
        $controller = new class($guard) extends LoginController {
            private $fakeGuard;
            public function __construct($guard) { $this->fakeGuard = $guard; }
            protected function guard() { return $this->fakeGuard; }
            public function tryLogin(Request $request) { return $this->attemptLogin($request); }
        };
        $this->assertFalse($controller->tryLogin(new Request(['email' => 'user@example.com', 'password' => 'test'])));
    }
}

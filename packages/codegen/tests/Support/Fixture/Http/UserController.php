<?php

declare(strict_types=1);

namespace Plumber\Codegen\Tests\Support\Fixture\Http;

final class UserController extends BaseController
{
    public function __construct() {}

    public function store(): array
    {
        return [];
    }

    public function destroy(): array
    {
        return [];
    }

    public static function make(): self
    {
        return new self();
    }

    private function hidden(): void {}
}

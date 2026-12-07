<?php

declare(strict_types=1);

namespace NandorDudas\Plumber\View;

use InvalidArgumentException;
use Throwable;

/**
 * Plain PHP templates. A template sees its data as variables, `$e(...)` to escape and `$view`
 * to render partials. Escape every untrusted value: nothing is escaped automatically.
 */
final readonly class View
{
    public function __construct(
        private string $directory,
    ) {}

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidArgumentException when the template doesn't exist.
     */
    public function render(string $template, array $data = []): string
    {
        $file = $this->directory . '/' . $template . '.php';
        if (str_contains($template, '..') || !is_file($file)) {
            throw new InvalidArgumentException("No template {$template}.");
        }

        $escape = static fn(mixed $value): string => htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8',
        );

        // A static closure so the template can't reach $this; EXTR_SKIP keeps $e and $view.
        $render = static function (string $__file, array $__data, View $view, \Closure $e): string {
            extract($__data, EXTR_SKIP);
            ob_start();
            try {
                require $__file;

                return (string) ob_get_clean();
            } catch (Throwable $t) {
                ob_end_clean();

                throw $t;
            }
        };

        return $render($file, $data, $this, $escape);
    }
}

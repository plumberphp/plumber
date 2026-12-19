<?php

declare(strict_types=1);

namespace Plumber\Codegen\Internal;

use Plumber\Result\Result;
use ReflectionClass;

use function Plumber\Result\err;

/**
 * Writes one class per controller whose constants are the route handlers of its public methods:
 * `Actions\User::store` is `[UserController::class, 'store']`. A trailing "Controller" is dropped from the name.
 * Controllers are found in a source directory and must autoload. Files generated earlier that no controller
 * produces any more are removed; other files in the target are left alone, even one that mentions the marker.
 *
 * @internal
 */
final readonly class Actions
{
    /**
     * @param non-empty-string $namespace namespace of the generated classes, no leading backslash
     *
     * @param bool $check write nothing; fail if the target differs from what would be written
     *
     * @return Result<list<string>, GenerationFailed> the paths written or kept, sorted
     */
    public function generate(string $source, string $target, string $namespace, bool $check = false): Result
    {
        if (!is_dir($source)) {
            return err(new GenerationFailed("Source directory {$source} does not exist."));
        }

        $classes = [];
        foreach (ClassLocator::in($source) as $class) {
            if (!class_exists($class)) {
                return err(new GenerationFailed("{$class} is declared in {$source} but does not autoload."));
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || $reflection->isEnum() || Renderer::methods($reflection) === []) {
                continue;
            }

            $name = preg_replace('/(?<=.)Controller$/', '', $reflection->getShortName());
            if (isset($classes[$name])) {
                return err(new GenerationFailed("{$classes[$name]->name} and {$class} would both generate {$name}."));
            }

            $classes[$name] = $reflection;
        }

        ksort($classes);
        $files = [];
        foreach ($classes as $name => $reflection) {
            $code = Renderer::render($namespace, $name, $reflection);
            if ($code instanceof GenerationFailed) {
                return err($code);
            }

            $files[$target . '/' . $name . '.php'] = $code;
        }

        return $check ? Output::stale($target, $files) : Output::write($target, $files);
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Presenter;

use App\JsonApi\ResourceObject;
use App\User\Entity\User;
use DateTimeInterface;
use Plumber\Routing\Router;

/**
 * A user as the /v1 API shows it: the JSON:API resource object, and the ETag that stands for its version.
 */
final readonly class UserPresenter
{
    public const string TYPE = 'users';

    public function __construct(
        private Router $router,
    ) {}

    public function resource(User $user): ResourceObject
    {
        return new ResourceObject(
            self::TYPE,
            (string) $user->id,
            [
                'name' => $user->name,
                'email' => $user->email,
                'status' => $user->status->value,
                'createdAt' => $user->createdAt->format(DateTimeInterface::ATOM),
            ],
            $this->router->url('v1.users.show', ['id' => $user->id]),
        );
    }

    public static function etag(User $user): string
    {
        return "\"{$user->version}\"";
    }
}

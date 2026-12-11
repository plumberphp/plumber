<?php

declare(strict_types=1);

use App\User\Entity\User;
use App\User\Enum\UserAction;
use App\User\Enum\UserStatus;
use App\User\Error\TransitionRefused;
use App\User\Error\VersionMismatch;
use App\User\Lifecycle\UserLifecycle;
use App\User\Repository\InMemoryUserRepository;
use Plumber\App;
use Plumber\Tests\Support\Requests;
use Psr\Http\Message\ResponseInterface;

/**
 * The account lifecycle (a nandordudas/state-machine Definition) through POST /v1/users/{id}/{action}, and
 * UserLifecycle on its own for the race a client can't stage.
 */
function exampleV1Act(App $app, int $id, string $action, string $etag, ?string $reason = null): ResponseInterface
{
    $request = $reason === null
        ? Requests::make('POST', "/v1/users/{$id}/{$action}")
        : Requests::json('POST', "/v1/users/{$id}/{$action}", ['meta' => ['reason' => $reason]], EXAMPLE_JSON_API);

    return exampleSend($app, exampleV1($request->withHeader('If-Match', $etag)));
}

/**
 * @return array{string, string} the status attribute and the ETag
 */
function exampleV1Status(ResponseInterface $response): array
{
    expect($response->getStatusCode())->toBe(200);

    return [Requests::decode($response)['data']['attributes']['status'], $response->getHeaderLine('ETag')];
}

describe('the user lifecycle', function (): void {
    it('suspends with a reason, reactivates, then closes for good', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $suspended = exampleV1Status(exampleV1Act($app, 1, 'suspend', '"1"', reason: 'Chargeback'));
        $active = exampleV1Status(exampleV1Act($app, 1, 'reactivate', '"2"'));
        $closed = exampleV1Status(exampleV1Act($app, 1, 'close', '"3"'));
        $again = exampleV1Act($app, 1, 'reactivate', '"4"');

        expect([$suspended, $active, $closed])->toBe([['suspended', '"2"'], ['active', '"3"'], ['closed', '"4"']])
            ->and($again->getStatusCode())->toBe(409)
            ->and(Requests::decode($again)['errors'][0]['detail'])->toBe("A closed user can't reactivate.");
    });

    it('names the guard\'s reason when it refuses, and changes nothing', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $refused = exampleV1Act($app, 1, 'suspend', '"1"', reason: '  ');

        expect($refused->getStatusCode())->toBe(422)
            ->and(Requests::decode($refused)['errors'])->toBe([[
                'status' => '422',
                'title' => 'Action refused',
                'detail' => 'A suspension needs a reason.',
                'code' => 'reason_required',
                'source' => ['pointer' => '/meta/reason'],
            ]])
            ->and(exampleV1Get($app, '/v1/users/1')->getHeaderLine('ETag'))->toBe('"1"');
    });

    it('needs If-Match like PATCH, and knows only its own actions', function (): void {
        $app = exampleApp();
        exampleV1Seed($app, 1);

        $stale = exampleV1Act($app, 1, 'close', '"7"');
        $missing = exampleSend($app, exampleV1(Requests::make('POST', '/v1/users/1/close')));
        $unknown = exampleV1Act($app, 1, 'delete', '"1"');

        expect([$stale->getStatusCode(), $missing->getStatusCode(), $unknown->getStatusCode()])->toBe([412, 428, 404]);
    });

    it('loses to a write that came between the read and its own', function (): void {
        $users = new InMemoryUserRepository();
        $read = exampleRepositoryWithUsers(static fn(): InMemoryUserRepository => $users, 1)->find(1)->unwrap();
        $users->changeStatus(1, 1, UserStatus::Suspended)->expect('Version 1 is current.');

        $lost = new UserLifecycle($users)->apply($read, UserAction::Close);

        expect($lost->unwrapErr())->toEqual(new VersionMismatch(1, 2))
            ->and($users->find(1)->unwrap()->status)->toBe(UserStatus::Suspended);
    });

    it('draws itself: every status reachable, closed the end', function (): void {
        $definition = UserLifecycle::definition();

        expect($definition->unreachableStates())->toBe([])
            ->and($definition->toMermaid())->toContain('suspended --> active')
            ->and(new UserLifecycle(new InMemoryUserRepository())->apply(
                new User(1, 'Ada', 'ada@example.com', new DateTimeImmutable(), status: UserStatus::Closed),
                UserAction::Close,
            )->unwrapErr())->toEqual(new TransitionRefused(UserAction::Close, UserStatus::Closed));
    });
});

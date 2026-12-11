<?php

declare(strict_types=1);

namespace App\User\Lifecycle;

use App\User\Contract\UserRepositoryInterface;
use App\User\Entity\User;
use App\User\Enum\UserAction as A;
use App\User\Enum\UserStatus as S;
use App\User\Error\TransitionRefused;
use App\User\Error\UserNotFound;
use App\User\Error\VersionMismatch;
use Dudas\StateMachine\Definition;
use Dudas\StateMachine\Exception\ConcurrentTransitionException;
use Dudas\StateMachine\Exception\GuardRejectedException;
use Dudas\StateMachine\Machine;
use Dudas\StateMachine\Store\AtomicCallbackStore;
use Dudas\StateMachine\TransitionContext;
use LogicException;
use Plumber\Result\Result;

use function Dudas\StateMachine\because;
use function Dudas\StateMachine\on;
use function Plumber\Result\err;

/**
 * An account's lifecycle as a state machine (nandordudas/state-machine):
 *
 *     active --suspend (needs a reason)--> suspended --reactivate--> active
 *     active, suspended --close--> closed (final)
 *
 * The definition is built once and shared: it holds no state, so it is safe in worker mode. Each apply() runs a
 * machine of its own over one user, writing through the repository's compare-and-set: a user changed since it was
 * read loses the race (VersionMismatch) instead of being overwritten.
 */
final readonly class UserLifecycle
{
    private Definition $definition;

    public function __construct(
        private UserRepositoryInterface $users,
    ) {
        $this->definition = self::definition();
    }

    public static function definition(): Definition
    {
        return Definition::builder()
            ->initial(S::Active)
            ->states(...S::cases())
            ->transition(on(A::Suspend, S::Active, S::Suspended, guard: because(
                static fn(TransitionContext $c): bool => (
                    is_string($c->payload['reason'] ?? null)
                    && trim($c->payload['reason']) !== ''
                ),
                'A suspension needs a reason.',
                code: 'reason_required',
                parameters: ['pointer' => '/meta/reason'],
            )), on(A::Reactivate, S::Suspended, S::Active), on(A::Close, [S::Active, S::Suspended], S::Closed))
            ->build();
    }

    /**
     * @param array<string, mixed> $payload what the guards read (a suspension's reason)
     *
     * @return Result<User, TransitionRefused|VersionMismatch|UserNotFound>
     */
    #[\NoDiscard]
    public function apply(User $user, A $action, array $payload = []): Result
    {
        /** @var Result<User, UserNotFound|VersionMismatch>|null $written */
        $written = null;
        $machine = new Machine(
            $this->definition,
            new AtomicCallbackStore(
                static fn(): string => $user->status->value,
                // The machine's write: the status moves only from the version the caller read.
                function (string $_, string $status) use ($user, &$written): bool {
                    $written = $this->users->changeStatus($user->id, $user->version, S::from($status));

                    return $written->isOk();
                },
            ),
        );

        try {
            $result = $machine->tryTransition($action, $payload);
        } catch (ConcurrentTransitionException $e) {
            // Lost the compare-and-set: the repository said why (the user changed meanwhile, or is gone).
            return $written ?? throw $e;
        }

        if ($result->ok()) {
            return $written ?? throw new LogicException('Every transition of the lifecycle changes the status.');
        }

        return err(
            new TransitionRefused(
                $action,
                $user->status,
                $result->failure instanceof GuardRejectedException ? $result->blockers() : [],
            ),
        );
    }
}

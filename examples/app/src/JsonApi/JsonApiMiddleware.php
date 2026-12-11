<?php

declare(strict_types=1);

namespace App\JsonApi;

use Override;
use Plumber\Http\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The JSON:API edge of a route group: refuses a request body in another media type (415), and renders every
 * ApiProblem and HttpException thrown inside as JSON:API errors, or as problem details when the client's Accept
 * names application/problem+json. Anything else is a defect and goes on to the framework's 500.
 */
final readonly class JsonApiMiddleware implements MiddlewareInterface
{
    public function __construct(
        private JsonApiResponder $responder,
    ) {}

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            // The spec allows no media type parameters except ext and profile, which this server supports neither of.
            if (
                $request->getBody()->getSize() !== 0
                && $request->getHeaderLine('Content-Type') !== JsonApiResponder::MEDIA_TYPE
            ) {
                throw new ApiProblem(
                    415,
                    'Unsupported Media Type',
                    'Send the request document as ' . JsonApiResponder::MEDIA_TYPE . '.',
                );
            }

            return $handler->handle($request);
        } catch (ApiProblem $problem) {
            return $this->render($problem, $request);
        } catch (HttpException $e) {
            return $this->render(ApiProblem::fromHttp($e), $request);
        }
    }

    private function render(ApiProblem $problem, ServerRequestInterface $request): ResponseInterface
    {
        $wantsProblem = str_contains($request->getHeaderLine('Accept'), JsonApiResponder::PROBLEM_TYPE);

        return $wantsProblem
            ? $this->responder->problem($problem, $request->getUri()->getPath())
            : $this->responder->errors($problem);
    }
}

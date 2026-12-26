<?php

namespace App\Support\Localization;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The errors the framework words itself (spec 053): translated as they are
 * rendered, with their status and shape unchanged. A policy refusal also gets
 * the `body.reason` a client reads instead of the text.
 */
class FrameworkErrors
{
    /**
     * The only texts looked up. Other messages can hold part of the request,
     * such as its path, which must never reach the translator as a key.
     */
    private const SENTENCES = [
        'Unauthenticated.',
        'This action is unauthorized.',
        'Too Many Attempts.',
        'CSRF token mismatch.',
        'Server Error',
        'Service Unavailable',
    ];

    public static function localize(Response $response, Throwable $e, Request $request): Response
    {
        if (! $response instanceof JsonResponse || ! $request->is('api/*')) {
            return $response;
        }

        $data = $response->getData(true);
        $previous = $e->getPrevious();

        if ($response->getStatusCode() === 403 && $previous instanceof AuthorizationException) {
            $data['body'] = ['reason' => 'unauthorized'];
        }

        if (is_string($data['message'] ?? null) && $data['message'] !== '') {
            $data['message'] = self::message($data['message'], $e, $previous);
        }

        return $response->setData($data);
    }

    private static function message(string $message, Throwable $e, ?Throwable $previous): string
    {
        // Never the model's class name, in any language.
        if ($e instanceof NotFoundHttpException && $previous instanceof ModelNotFoundException) {
            return __('Not Found');
        }

        // These two name the route, so their English stays and only a
        // translation replaces them.
        if (app()->getLocale() !== Locale::DEFAULT) {
            if ($e instanceof MethodNotAllowedHttpException) {
                return __('Method Not Allowed');
            }

            if ($e instanceof NotFoundHttpException && str_starts_with($message, 'The route ')) {
                return __('Not Found');
            }
        }

        return in_array($message, self::SENTENCES, true) ? __($message) : $message;
    }
}

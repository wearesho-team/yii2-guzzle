<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle\Log;

use GuzzleHttp;
use Psr\Http\Message;
use Wearesho\Yii\Guzzle\LogOptions;

/**
 * @phpstan-import-type MaskFields from LogOptions
 * @psalm-import-type MaskFields from LogOptions
 */
class Middleware
{
    /** @var string[]|\Closure[] */
    private array $exclude;

    private RepositoryInterface $repository;

    private readonly FieldMask $maskFields;

    /** @param MaskFields $maskFields */
    public function __construct(RepositoryInterface $repository, array $exclude = [], array $maskFields = [])
    {
        $this->maskFields = FieldMask::fromOption($maskFields);
        foreach ($exclude as $key => $rule) {
            if (is_callable($rule)) {
                continue;
            }
            if (is_string($rule) && (preg_match($rule, '') !== false)) {
                continue;
            }
            throw new \InvalidArgumentException(
                "Invalid exclude rule [$key]: must be \\Closure or RegExp string"
            );
        }
        $this->exclude = $exclude;
        $this->repository = $repository;
    }

    public function __invoke(callable $handler): \Closure
    {
        return function (Message\RequestInterface $request, array $options) use ($handler) {
            $mask = $this->maskFields;
            if (array_key_exists(LogOptions::MASK_FIELDS, $options)) {
                $mask = $mask->with(FieldMask::fromOption($options[LogOptions::MASK_FIELDS]));
                unset($options[LogOptions::MASK_FIELDS]);
            }

            $pending = $mask->isEmpty() ? $handler($request, $options) : null;
            foreach ($this->exclude as $rule) {
                $excluded = is_callable($rule)
                    ? $rule($request)
                    : preg_match((string)$rule, (string)$request->getUri());
                if ($excluded) {
                    return $pending ?? $handler($request, $options);
                }
            }

            $loggedRequest = $mask->isEmpty() ? $request : MaskedMessage::request($request, $mask->request);
            return ($pending ?? $handler($request, $options))->then(
                function (Message\ResponseInterface $response) use ($loggedRequest, $mask) {
                    $loggedResponse = $mask->isEmpty()
                        ? $response
                        : MaskedMessage::response($response, $mask->response);
                    $this->repository->save($loggedRequest, $loggedResponse);
                    return $response;
                },
                function ($reason) use ($loggedRequest, $mask) {
                    $exception = $reason instanceof \Throwable ? $reason : null;
                    $response = $reason instanceof GuzzleHttp\Exception\RequestException
                        ? $reason->getResponse()
                        : null;
                    if (!$mask->isEmpty() && $response !== null) {
                        $response = MaskedMessage::response($response, $mask->response);
                    }
                    $this->repository->save($loggedRequest, $response, $exception);

                    return GuzzleHttp\Promise\Create::rejectionFor($reason);
                }
            );
        };
    }
}

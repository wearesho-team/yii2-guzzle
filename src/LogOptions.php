<?php

declare(strict_types=1);

namespace Wearesho\Yii\Guzzle;

/**
 * @phpstan-type BodyMaskCallback callable(string, string): string
 * @phpstan-type MaskFields array{
 *     request?: array{
 *         headers?: list<string>,
 *         query?: list<string>,
 *         form?: list<string>,
 *         json?: list<string>,
 *         callback?: BodyMaskCallback
 *     },
 *     response?: array{
 *         headers?: list<string>,
 *         form?: list<string>,
 *         json?: list<string>,
 *         callback?: BodyMaskCallback
 *     }
 * }
 * @psalm-type BodyMaskCallback = callable(string, string): string
 * @psalm-type MaskFields = array{
 *     request?: array{
 *         headers?: list<string>,
 *         query?: list<string>,
 *         form?: list<string>,
 *         json?: list<string>,
 *         callback?: BodyMaskCallback
 *     },
 *     response?: array{
 *         headers?: list<string>,
 *         form?: list<string>,
 *         json?: list<string>,
 *         callback?: BodyMaskCallback
 *     }
 * }
 */
final class LogOptions
{
    public const string MASK_FIELDS = 'yii2_guzzle_log_mask_fields';
}

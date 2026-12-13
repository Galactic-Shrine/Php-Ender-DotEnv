<?php declare(strict_types=1);
/*
 * This file is part of Ender\DotEnv.
 *
 * Copyright (c) Galactic-Shrine <support@galactic-shrine.com> and Contributors
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace GalacticShrine\Ender\DotEnv\Exception;

use GalacticShrine\Translation\Contracts\PublicException;
use GalacticShrine\Translation\Contracts\TranslatableExceptionInterface;

final class DotEnvException extends \RuntimeException implements TranslatableExceptionInterface {
    use PublicException;
}

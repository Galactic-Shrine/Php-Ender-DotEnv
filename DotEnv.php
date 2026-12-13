<?php declare(strict_types=1);
/*
 * This file is part of Ender\DotEnv.
 *
 * Copyright (c) Galactic-Shrine <support@galactic-shrine.com> and Contributors
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace GalacticShrine\Ender\DotEnv;

use GalacticShrine\Ender\DotEnv\Exception\DotEnvException;

/**
 * PHP-only .env loader. Does not execute PHP, shell commands, or substitutions.
 * Supports export, quoted/unquoted values, # comments, ${VAR} / $VAR,
 * and Symfony-style environment file precedence.
 * 
 * Chargeur de fichier .env exclusivement en PHP. N'exécute ni code PHP, ni commandes shell, ni substitutions.
 * Prend en charge les exportations, les valeurs entre guillemets ou sans guillemets, les commentaires #, ${VAR} / $VAR,
 * ainsi que la hiérarchie des fichiers d'environnement à la manière de Symfony.
 */
final class DotEnv {

    public function __construct(private readonly bool $UsePutEnv = false) {}

    /** @return array<string, string> Parsed variables, in load order. */
    public function Parse(string $Content, array $Context = []): array {

        $Variables = [];
        $Lines = preg_split('/\r\n|\n|\r/', $Content);

        if ($Lines === false) {

            throw DotEnvException::ForPublicMessage('ender.dotenv.split_failed', 'The environment file could not be parsed.', 'Failed to split dotenv file.');
        }

        foreach ($Lines as $Index => $Line) {

            $Line = trim($Line);

            if ($Line === '' || str_starts_with($Line, '#')) {

                continue;
            }

            if (str_starts_with($Line, 'export ')) {

                $Line = ltrim(substr($Line, 7)); 
            }

            if (!preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\z/sD', $Line, $Matches)) {

                throw DotEnvException::ForPublicMessage('ender.dotenv.assignment_invalid', 'Invalid environment assignment on line {line}.', 'Invalid dotenv assignment at line ' . ($Index + 1), parameters: ['line' => $Index + 1]);
            }

            $Name = $Matches[1];
            $Raw = ltrim($Matches[2]);

            if ($Raw !== '' && ($Raw[0] === '"' || $Raw[0] === "'")) {

                $Quote = $Raw[0];
                $Value = '';
                $Closed = false;

                for ($Pos = 1, $Length = strlen($Raw); $Pos < $Length; ++$Pos) {

                    if ($Raw[$Pos] === $Quote) {

                        $Closed = true; 
                        ++$Pos; 
                        break;
                    }

                    if ($Raw[$Pos] === '\\' && $Quote === '"' && $Pos + 1 < $Length) {

                        ++$Pos;
                        $Value .= match ($Raw[$Pos]) {

                            'n' => "\n", 'r' => "\r", 't' => "\t", '"' => '"', '\\' => '\\', '$' => '\\$',
                            default => '\\' . $Raw[$Pos],
                        };

                        continue;
                    }

                    $Value .= $Raw[$Pos];
                }

                if (!$Closed || !preg_match('/\A\s*(?:#.*)?\z/sD', substr($Raw, $Pos))) {

                    throw DotEnvException::ForPublicMessage('ender.dotenv.quoted_value_invalid', 'Invalid quoted environment value on line {line}.', 'Invalid quoted value at line ' . ($Index + 1), parameters: ['line' => $Index + 1]);
                }

                if ($Quote === '"') {
                    $Value = $this->Expand($Value, [...$Context, ...$Variables]);
                }

            } else {

                $Value = rtrim(preg_replace('/\s+#.*\z/', '', $Raw) ?? $Raw);
                $Value = $this->Expand($Value, [...$Context, ...$Variables]);
            }

            $Variables[$Name] = $Value;
        }

        return $Variables;
    }

    /** @return array<string, string> */
    public function Load(string ...$Paths): array {

        $Loaded = [];

        foreach ($Paths as $Path) {

            if (!is_file($Path) || !is_readable($Path)) {

                throw DotEnvException::ForPublicMessage('ender.dotenv.read_failed', 'The environment file cannot be read.', 'Cannot read dotenv file: ' . $Path);
            }

            $Content = file_get_contents($Path);

            if ($Content === false) {

                throw DotEnvException::ForPublicMessage('ender.dotenv.read_failed', 'The environment file cannot be read.', 'Cannot read dotenv file: ' . $Path);
            }

            $Parsed = $this->Parse($Content, [...$this->Environment(), ...$Loaded]);
            $Loaded = array_replace($Loaded, $Parsed);
        }

        $this->Populate($Loaded);
        return $Loaded;
    }

    /**
     * Loads .env, .env.local, .env.{environment}, .env.{environment}.local.
     * Real process variables win by default; .env.local is skipped for test.
     * 
     * Charge les fichiers .env, .env.local, .env.{environment} et .env.{environment}.local.
     * Les variables de processus réelles prévalent par défaut ; le fichier .env.local est ignoré lors des tests.
     * @return array<string, string>
     */
    public function BootEnv(string $Root, string $DefaultEnv = 'dev', string $EnvironmentName = 'APP_ENV', bool $OverrideExisting = false): array {

        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $EnvironmentName)) {

            throw DotEnvException::ForPublicMessage('ender.dotenv.variable_name_invalid', 'An environment variable name is invalid.', 'Invalid environment variable name.');
        }

        $Root = rtrim($Root, '/\\');
        $Base = $Root . '/.env';
        $Original = $this->Environment();
        $Files = is_file($Base) ? [$Base] : [];
        $Values = [];

        if ($Files !== []) {

            $Text = file_get_contents($Base);

            if ($Text === false) {

                throw DotEnvException::ForPublicMessage('ender.dotenv.read_failed', 'The environment file cannot be read.', 'Cannot read dotenv file: ' . $Base);
            }

            $Values = $this->Parse($Text, $Original);
        }

        $Env = $Original[$EnvironmentName] ?? $Values[$EnvironmentName] ?? $DefaultEnv;
        if (!preg_match('/\A[a-zA-Z0-9_-]+\z/D', $Env)) {

            throw DotEnvException::ForPublicMessage('ender.dotenv.environment_name_invalid', 'The environment name is invalid.', 'Invalid environment name.');
        }

        $OptionalFiles = [
            $Env === 'test' ? null : $Root . '/.env.local',
            $Root . '/.env.' . $Env,
            $Root . '/.env.' . $Env . '.local',
        ];

        foreach ($OptionalFiles as $File) {

            if ($File === null || !is_file($File)) {

                continue;
            }

            $Text = file_get_contents($File);

            if ($Text === false) {

                throw DotEnvException::ForPublicMessage('ender.dotenv.read_failed', 'The environment file cannot be read.', 'Cannot read dotenv file: ' . $File);
            }

            $Values = array_replace($Values, $this->Parse($Text, [...$Original, ...$Values]));
        }

        $Values[$EnvironmentName] = $Env;
        $this->Populate($Values, $OverrideExisting);
        return $Values;
    }

    /** @param array<string,string> $Values */
    public function Populate(array $Values, bool $OverrideExisting = false): void {

        $System = $this->Environment();

        foreach ($Values as $Key => $Value) {

            if (!$OverrideExisting && array_key_exists($Key, $System)) {

                continue;
            }

            $_ENV[$Key] = $Value;
            $_SERVER[$Key] = $Value;

            if ($this->UsePutEnv) {

                putenv($Key . '=' . $Value);
            }
        }
    }

    /** @return array<string,string> */
    private function Environment(): array {

        $Values = [];
        $System = getenv();

        if (is_array($System)) {

            foreach ($System as $Key => $Value) {

                if (is_string($Key) && is_string($Value)) {
                    
                    $Values[$Key] = $Value;
                }
            }
        }

        foreach ([$_SERVER, $_ENV] as $Source) {

            foreach ($Source as $Key => $Value) {

                if (is_string($Key) && is_string($Value)) {
                    
                    $Values[$Key] = $Value;
                }
            }
        }

        return $Values;
    }

    /** @param array<string,string> $Context */
    private function Expand(string $Raw, array $Context): string {

        // Escaped dollars are protected until all substitutions finish.
        // Les dollars échappés sont protégés jusqu'à ce que toutes les substitutions soient terminées.
        $Raw = str_replace('\\$', "\x01", $Raw);
        $Expanded = preg_replace_callback(
            '/\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))/',
            static fn (array $Match): string => $Context[$Match[1] !== '' ? $Match[1] : $Match[2]] ?? '', 
            $Raw
        );

        return str_replace("\x01", '$', $Expanded ?? $Raw);
    }
}

<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Dotenv;

use GalacticShrine\Ender\Dotenv\Exception\DotenvException;

/**
 * PHP-only .env loader. Does not execute PHP, shell commands, or substitutions.
 * Supports export, quoted/unquoted values, # comments, ${VAR} / $VAR,
 * and Symfony-style environment file precedence.
 */
final class Dotenv
{
    public function __construct(private readonly bool $UsePutenv = false) {}

    /** @return array<string, string> Parsed variables, in load order. */
    public function Parse(string $Content, array $Context = []): array
    {
        $Variables = [];
        $Lines = preg_split('/\r\n|\n|\r/', $Content);
        if ($Lines === false) { throw new DotenvException('Failed to split dotenv file.'); }
        foreach ($Lines as $Index => $Line) {
            $Line = trim($Line);
            if ($Line === '' || str_starts_with($Line, '#')) { continue; }
            if (str_starts_with($Line, 'export ')) { $Line = ltrim(substr($Line, 7)); }
            if (!preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\z/sD', $Line, $Matches)) {
                throw new DotenvException('Invalid dotenv assignment at line ' . ($Index + 1));
            }
            $Name = $Matches[1];
            $Raw = ltrim($Matches[2]);
            if ($Raw !== '' && ($Raw[0] === '"' || $Raw[0] === "'")) {
                $Quote = $Raw[0];
                $Value = '';
                $Closed = false;
                for ($Pos = 1, $Length = strlen($Raw); $Pos < $Length; ++$Pos) {
                    if ($Raw[$Pos] === $Quote) { $Closed = true; ++$Pos; break; }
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
                    throw new DotenvException('Invalid quoted value at line ' . ($Index + 1));
                }
                if ($Quote === '"') { $Value = $this->Expand($Value, [...$Context, ...$Variables]); }
            } else {
                $Value = rtrim(preg_replace('/\s+#.*\z/', '', $Raw) ?? $Raw);
                $Value = $this->Expand($Value, [...$Context, ...$Variables]);
            }
            $Variables[$Name] = $Value;
        }
        return $Variables;
    }

    /** @return array<string, string> */
    public function Load(string ...$Paths): array
    {
        $Loaded = [];
        foreach ($Paths as $Path) {
            if (!is_file($Path) || !is_readable($Path)) {
                throw new DotenvException('Cannot read dotenv file: ' . $Path);
            }
            $Content = file_get_contents($Path);
            if ($Content === false) { throw new DotenvException('Cannot read dotenv file: ' . $Path); }
            $Parsed = $this->Parse($Content, [...$this->Environment(), ...$Loaded]);
            $Loaded = array_replace($Loaded, $Parsed);
        }
        $this->Populate($Loaded);
        return $Loaded;
    }

    /**
     * Loads .env, .env.local, .env.{environment}, .env.{environment}.local.
     * Real process variables win by default; .env.local is skipped for test.
     * @return array<string, string>
     */
    public function BootEnv(string $Root, string $DefaultEnv = 'dev', string $EnvironmentName = 'APP_ENV', bool $OverrideExisting = false): array
    {
        if (!preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $EnvironmentName)) {
            throw new DotenvException('Invalid environment variable name.');
        }
        $Root = rtrim($Root, '/\\');
        $Base = $Root . '/.env';
        $Original = $this->Environment();
        $Files = is_file($Base) ? [$Base] : [];
        $Values = [];
        if ($Files !== []) {
            $Text = file_get_contents($Base);
            if ($Text === false) { throw new DotenvException('Cannot read dotenv file: ' . $Base); }
            $Values = $this->Parse($Text, $Original);
        }
        $Env = $Original[$EnvironmentName] ?? $Values[$EnvironmentName] ?? $DefaultEnv;
        if (!preg_match('/\A[a-zA-Z0-9_-]+\z/D', $Env)) {
            throw new DotenvException('Invalid environment name.');
        }
        $OptionalFiles = [
            $Env === 'test' ? null : $Root . '/.env.local',
            $Root . '/.env.' . $Env,
            $Root . '/.env.' . $Env . '.local',
        ];
        foreach ($OptionalFiles as $File) {
            if ($File === null || !is_file($File)) { continue; }
            $Text = file_get_contents($File);
            if ($Text === false) { throw new DotenvException('Cannot read dotenv file: ' . $File); }
            $Values = array_replace($Values, $this->Parse($Text, [...$Original, ...$Values]));
        }
        $Values[$EnvironmentName] = $Env;
        $this->Populate($Values, $OverrideExisting);
        return $Values;
    }

    /** @param array<string,string> $Values */
    public function Populate(array $Values, bool $OverrideExisting = false): void
    {
        $System = $this->Environment();
        foreach ($Values as $Key => $Value) {
            if (!$OverrideExisting && array_key_exists($Key, $System)) { continue; }
            $_ENV[$Key] = $Value;
            $_SERVER[$Key] = $Value;
            if ($this->UsePutenv) { putenv($Key . '=' . $Value); }
        }
    }

    /** @return array<string,string> */
    private function Environment(): array
    {
        $Values = [];
        $System = getenv();
        if (is_array($System)) {
            foreach ($System as $Key => $Value) {
                if (is_string($Key) && is_string($Value)) { $Values[$Key] = $Value; }
            }
        }
        foreach ([$_SERVER, $_ENV] as $Source) {
            foreach ($Source as $Key => $Value) {
                if (is_string($Key) && is_string($Value)) { $Values[$Key] = $Value; }
            }
        }
        return $Values;
    }

    /** @param array<string,string> $Context */
    private function Expand(string $Raw, array $Context): string
    {
        // Escaped dollars are protected until all substitutions finish.
        $Raw = str_replace('\\$', "\x01", $Raw);
        $Expanded = preg_replace_callback('/\$(?:\{([A-Za-z_][A-Za-z0-9_]*)\}|([A-Za-z_][A-Za-z0-9_]*))/',
            static fn (array $Match): string => $Context[$Match[1] !== '' ? $Match[1] : $Match[2]] ?? '', $Raw);
        return str_replace("\x01", '$', $Expanded ?? $Raw);
    }
}

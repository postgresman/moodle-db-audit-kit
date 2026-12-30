<?php

declare(strict_types=1);

namespace MoodleDbAuditKit\Configuration;

use MoodleDbAuditKit\DTO\Configuration;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final class ConfigurationLoader
{
    public function __construct(private readonly ConfigurationValidator $validator = new ConfigurationValidator())
    {
    }

    /**
     * @param array<string, string>|null $environment defaults to the process environment
     *
     * @throws ConfigurationException
     */
    public function load(string $path, ?array $environment = null): Configuration
    {
        $contents = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        if ($contents === false) {
            throw new ConfigurationException(sprintf(
                'Configuration file "%s" does not exist or is not readable. '
                . 'Copy config/audit.example.yaml to get started.',
                $path,
            ));
        }

        try {
            $data = Yaml::parse($contents, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
        } catch (ParseException $exception) {
            // The parser message quotes the offending line, which may hold a
            // secret, so only the line number is reported.
            $line = $exception->getParsedLine();

            throw new ConfigurationException(sprintf(
                'Configuration file "%s" is not valid YAML%s. Check indentation, quoting and duplicate keys.',
                $path,
                $line > 0 ? sprintf(' (near line %d)', $line) : '',
            ));
        }

        if (!is_array($data)) {
            throw new ConfigurationException(sprintf(
                'Configuration file "%s" must contain the sections: database, audit, report.',
                $path,
            ));
        }

        return $this->validator->validate($data, $environment ?? getenv());
    }
}

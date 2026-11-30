<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

/**
 * Brewless answered and said no. `status` is the HTTP status: 401 a wrong
 * signature or a clock more than five minutes off, 422 a path or redirect it
 * does not take (`errors` names the fields), 423 an organisation that is
 * blocked. Sending the same again gives the same answer, so a queued publish
 * is not tried again after this.
 */
final class EdgeRefused extends EdgeException
{
    /**
     * @param  array<string, list<string>>  $errors  per field, what Brewless did not take (422 only)
     */
    public function __construct(string $message, public readonly int $status, public readonly array $errors = [])
    {
        parent::__construct($message, $status);
    }

    /**
     * @param  array<array-key, mixed>  $errors
     */
    public static function answered(int $status, ?string $message, array $errors = []): self
    {
        $fields = [];

        foreach ($errors as $field => $messages) {
            if (is_string($field) && is_array($messages)) {
                $fields[$field] = array_values(array_filter($messages, is_string(...)));
            }
        }

        return new self('Brewless refused to publish to the edge ('.$status.')'.($message !== null && $message !== '' ? ': '.$message : '.'), $status, $fields);
    }

    /** A path or redirect Brewless does not take: see `errors`. */
    public function isInvalid(): bool
    {
        return $this->status === 422;
    }
}

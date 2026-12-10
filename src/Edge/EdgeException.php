<?php

declare(strict_types=1);

namespace Brewless\Laravel\Edge;

use RuntimeException;

/**
 * Something publishing to the edge could not do. Edge::publish() and
 * Edge::redirects() only throw it for input that can never be sent (a path
 * that is not a path, a redirect without a target): Brewless being away or
 * the key missing never reaches the application there. The synchronous
 * variants and the client throw it for every failure. The message never
 * holds the key.
 */
class EdgeException extends RuntimeException
{
    public static function invalidPath(string $path): self
    {
        return new self('"'.$path.'" cannot be published to the edge: give a path that starts with / or an https:// URL on one of the environment\'s own hostnames.');
    }

    public static function invalidRedirect(string $where, string $why): self
    {
        return new self('The redirect '.$where.' cannot be sent to the edge: '.$why.'.');
    }

    public static function tooManyRedirects(int $count): self
    {
        return new self('The edge takes at most '.EdgeClient::MAX_REDIRECTS.' redirects; '.$count.' were given.');
    }

    public static function tooManyMcpServers(int $count): self
    {
        return new self('The edge answers for at most '.EdgeClient::MAX_MCP_SERVERS.' MCP servers; '.$count.' were given.');
    }

    public static function tooManyPaths(int $count): self
    {
        return new self('One request publishes at most '.EdgeClient::MAX_PATHS.' paths; '.$count.' were given. Edge::publish() takes any number and sends them in parts.');
    }

    public static function unreadableFile(string $file): self
    {
        return new self('The redirects file '.$file.' does not exist or cannot be read.');
    }

    public static function unexpectedAnswer(int $status): self
    {
        return new self('Brewless answered '.$status.' without the operation the client expected.');
    }

    public static function invalidCollection(string $collection): self
    {
        return new self('"'.$collection.'" is not a collection of the database at the edge: give a lowercase name of letters, digits and _ that starts with a letter, at most 40 long, as `edge.routes` in brewless.yml names it.');
    }

    public static function invalidKey(string $collection): self
    {
        return new self('A row of "'.$collection.'" needs a key of 1 to '.EdgeData::MAX_KEY.' characters.');
    }

    public static function refusedField(string $collection, string $field): self
    {
        return new self('"'.$field.'" is not published to the database at the edge of "'.$collection.'": everybody can read that database, and the name says it is personal or secret. Leave it out of toEdge().');
    }

    public static function rowTooLarge(string $collection, string $key, int $bytes): self
    {
        return new self('The row "'.$key.'" of "'.$collection.'" is '.$bytes.' bytes as JSON; the database at the edge takes rows of at most '.EdgeData::MAX_ROW_BYTES.' bytes.');
    }

    public static function edgeDatabase(string $reason): self
    {
        return new self('The database at the edge refused: '.$reason);
    }

    public static function unwritable(string $reason): self
    {
        return new self('The request for Brewless could not be written as JSON: '.$reason.'.');
    }
}

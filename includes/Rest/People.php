<?php

declare(strict_types=1);

namespace FolderFolio\Rest;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Who made a folder is told to the people WordPress lets list its users.
 *
 * Every folder, and every smart folder, carries the id of the person who
 * made it (`created_by`). The REST API sent it to anyone who may use
 * folders — an Author read the administrator's id off every folder — and
 * nothing on any screen uses it (security audit, B1). It stays in the data
 * and in the facade; over REST it is null for a person without
 * `list_users`, which is core's own line for seeing who the users are.
 */
final class People
{
    public static function mayBeNamed(): bool
    {
        return current_user_can('list_users');
    }

    /**
     * One folder, or one smart folder.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    public static function row(array $row): array
    {
        if (array_key_exists('created_by', $row) && !self::mayBeNamed()) {
            $row['created_by'] = null;
        }

        return $row;
    }

    /**
     * A tree, in place: at the folder limit it is tens of megabytes, and a
     * copy of it for every reader who is not an administrator is what the
     * tree read was rewritten not to make (audit, L1).
     *
     * @param array<int|string, mixed> $nodes
     */
    public static function leaveOut(array &$nodes): void
    {
        if (self::mayBeNamed()) {
            return;
        }

        self::blank($nodes);
    }

    /**
     * @param array<int|string, mixed> $nodes
     */
    private static function blank(array &$nodes): void
    {
        foreach ($nodes as &$node) {
            if (!is_array($node)) {
                continue;
            }

            if (array_key_exists('created_by', $node)) {
                $node['created_by'] = null;
            }

            if (isset($node['children']) && is_array($node['children']) && [] !== $node['children']) {
                self::blank($node['children']);
            }
        }
    }
}

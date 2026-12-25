<?php
/**
 * Stubs for NewGroupTextTest: PeepSo's group model as it creates a community. It inserts the post with
 * the name, then updates it with everything (group.php), and WordPress takes one level of backslashes
 * off at each write. Loaded only inside a PHPUnit subprocess.
 *
 *   $GLOBALS['__ng']  list<array{name: string, description: string}>  the communities as stored
 */

declare(strict_types=1);

namespace {
    $GLOBALS['__ng'] = [];

    final class PeepSoGroup
    {
        private int $id;

        /** @param array{owner_id: int, name: string, description: string, meta: array<string, int>} $data */
        public function __construct(?int $id, array $data)
        {
            $this->id = count($GLOBALS['__ng']) + 1;
            $GLOBALS['__ng'][] = [
                'name'        => stripslashes($data['name']),
                'description' => stripslashes($data['description']),
            ];
        }

        public function get(string $property): int
        {
            return $property === 'id' ? $this->id : throw new \LogicException($property);
        }
    }

    function wp_slash(string $value): string
    {
        return addslashes($value);
    }
}

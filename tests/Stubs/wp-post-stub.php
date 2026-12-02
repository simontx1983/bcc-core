<?php
/**
 * The one field of WordPress's WP_Post that the group status listener
 * reads. Required from setUp() of a #[RunTestsInSeparateProcesses] class,
 * never at file scope, so no other suite sees it.
 */

declare(strict_types=1);

if (!class_exists('WP_Post', false)) {
    final class WP_Post
    {
        public string $post_type = '';
    }
}

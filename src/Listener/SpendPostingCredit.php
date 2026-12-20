<?php

namespace ErnestDefoe\Kiosk\Listener;

use ErnestDefoe\Kiosk\Service\Credits;
use Flarum\Discussion\Event\Started;

/**
 * A discussion started in a tag where posting is paid spends one listing
 * credit (a posting pass is not spent). The policy already refused anyone
 * with neither, so here there is always something to spend.
 */
class SpendPostingCredit
{
    public function __construct(private Credits $credits)
    {
    }

    public function handle(Started $event): void
    {
        // Metered tags (Extend\MeteredPosting) spend through the extension that meters them.
        $paid = array_values(array_diff($this->credits->tags()['post'], $this->credits->metered()));
        if (! $paid) {
            return;
        }

        $tags = resolve(\Illuminate\Database\ConnectionInterface::class)->table('discussion_tag')
            ->where('discussion_id', $event->discussion->id)->pluck('tag_id')->map(fn ($v) => (int) $v)->all();
        $here = array_values(array_intersect($tags, $paid));

        if ($here) {
            $this->credits->spend($event->actor, 'post', $here);
        }
    }
}

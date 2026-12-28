<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Services\CustomTexts;

/** Settings → Names and texts: only the admin changes the words of the system. */
final class TextController
{
    public function index(): void
    {
        Auth::requireRole('admin');
        $all = CustomTexts::all();
        $q = mb_substr(trim((string) input('q', '')), 0, 200);
        $with = $q === '' ? '' : mb_substr(trim((string) input('with', '')), 0, 200);
        $changed = array_values(array_filter($all, static fn ($t) => $t['changed']));
        $show = in_array(input('show'), ['changed', 'all'], true) ? (string) input('show') : 'names';
        $rows = match (true) {
            $with !== '' => CustomTexts::replacing($all, $q, $with),
            $q !== '' => CustomTexts::search($all, $q),
            $show === 'changed' => $changed,
            $show === 'all' => array_values($all),
            default => CustomTexts::names($all),
        };
        [$page, $pager] = paginate($rows);
        $wrong = $_SESSION['texts_wrong'] ?? []; // typed but not saved: shown again with the reason
        $more = $_SESSION['texts_more'] ?? [];
        unset($_SESSION['texts_wrong'], $_SESSION['texts_more']);
        foreach (array_reverse(array_keys($wrong)) as $id) {
            $page = array_filter($page, static fn ($t) => $t['id'] !== $id);
            if (isset($all[$id])) {
                array_unshift($page, $all[$id]);
            }
        }
        view('settings/texts', [
            'title' => __('Names and texts'),
            'rows' => $page,
            'pager' => $pager,
            'total' => count($rows),
            'wrong' => $wrong,
            'more' => $more,
            'q' => $q,
            'with' => $with,
            'everywhere' => $with !== '' || ($q !== '' && CustomTexts::replacing($all, $q, '✱') !== []), // a text has this word as it is
            'show' => $q !== '' ? '' : $show,
            'counts' => ['names' => count(CustomTexts::names($all)), 'changed' => count($changed), 'all' => count($all)],
        ]);
    }

    public function save(): void
    {
        Auth::requireRole('admin');
        $r = CustomTexts::save(['ar' => $_POST['ar'] ?? [], 'en' => $_POST['en'] ?? []], is_array($_POST['was'] ?? null) ? $_POST['was'] : []);
        if ($r['saved']) {
            flash('success', __(':n texts changed. They show everywhere now.', [':n' => $r['saved']]));
        }
        if ($r['restored']) {
            flash('success', __(':n texts are back to the original.', [':n' => $r['restored']]));
        }
        if ($r['wrong']) {
            $_SESSION['texts_wrong'] = $r['wrong'];
            flash('error', __(':n texts were not saved: the reason is under each of them.', [':n' => count($r['wrong'])]));
        } elseif (!$r['saved'] && !$r['restored']) {
            flash('info', __('Nothing was changed.'));
        }
        if (!input('with')) { // the name changed here is a part of other sentences too: offer to change it there
            $all = CustomTexts::all();
            foreach (array_slice($r['names'], 0, 5, true) as $from => $to) {
                if ($n = count(CustomTexts::replacing($all, (string) $from, $to))) {
                    $_SESSION['texts_more'][] = ['from' => (string) $from, 'to' => $to, 'count' => $n];
                }
            }
        }
        // After changing a word everywhere, page 1 has the texts that are left
        redirect('/settings/texts', ['q' => input('q'), 'with' => input('with'), 'show' => input('show'), 'page' => input('with') ? null : input('page')]);
    }
}

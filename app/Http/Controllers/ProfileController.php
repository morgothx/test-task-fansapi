<?php

namespace App\Http\Controllers;

use App\Models\Profile;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A read-only page to see what a refresh did to the stored data. It answers only where the simulated upstream is
 * switched on (like the demo commands): a real deployment would put a page like this behind authentication.
 */
class ProfileController extends Controller
{
    private const MAX_TERM = 64;

    private const PER_PAGE = 25;

    private const ATTEMPTS_SHOWN = 10;

    public function index(Request $request): View
    {
        abort_unless(config('fansapi.fake_upstream.enabled'), 404);

        $term = trim((string) $request->query('q', ''));
        abort_if(mb_strlen($term) > self::MAX_TERM, 422, 'The search term is at most '.self::MAX_TERM.' characters.');
        $refresh = max(0, min(60, (int) $request->query('refresh', 0)));

        return view('profiles.index', [
            'profiles' => $this->profiles($term),
            'term' => $term,
            'refresh' => $refresh,
        ]);
    }

    public function show(Profile $profile): View
    {
        abort_unless(config('fansapi.fake_upstream.enabled'), 404);

        return view('profiles.show', [
            'profile' => $profile,
            'attempts' => $profile->attempts()->latest('id')->limit(self::ATTEMPTS_SHOWN)->get(),
        ]);
    }

    /** @return Paginator<int, Profile> */
    private function profiles(string $term): Paginator
    {
        $profiles = $term === ''
            ? Profile::query()->orderBy('username')->simplePaginate(self::PER_PAGE)
            : Profile::search(addcslashes($term, '%_\\'))->simplePaginate(self::PER_PAGE); // the engine puts the term in a LIKE: %, _ and \ stay literal

        return $profiles->withQueryString();
    }
}

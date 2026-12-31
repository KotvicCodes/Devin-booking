<?php

namespace App\Support;

use Illuminate\Http\Request;

/** Tells visitors apart without storing their IP address: the database ends up in the backups. */
final class Visitor
{
    /** The key matters, because a plain hash of an address can be reversed by trying them all. */
    public static function fingerprint(Request $request): string
    {
        return hash_hmac('sha256', $request->ip() ?? 'unknown', (string) config('app.key'));
    }
}

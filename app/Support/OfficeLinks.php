<?php

namespace App\Support;

use App\Models\Company;

/** 自社の公開窓口と Google Chat の画面だけを開く。送信や Webhook の呼び出しはしない。 */
final class OfficeLinks
{
    /** @return array{website: ?string, space: string} */
    public static function for(Company $company): array
    {
        $links = ['website' => null, 'space' => 'https://chat.google.com/'];
        if ($company->id !== config('torudake.office.company_id')) {
            return $links;
        }

        foreach (array_keys($links) as $key) {
            $url = config('torudake.office.'.$key);
            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || ! str_starts_with($url, 'https://')) {
                continue;
            }

            $parts = parse_url($url);
            if ($parts === false || array_intersect(['user', 'pass', 'port', 'query'], array_keys($parts))) {
                continue;
            }

            if ($key === 'space' && ! preg_match('~^https://(?:chat\.google\.com/(?:room/|space/|u/\d+/room/)|mail\.google\.com/chat/u/\d+/#chat/space/)[a-zA-Z0-9_-]+/?$~D', $url)) {
                continue;
            }
            $links[$key] = $url;
        }

        return $links;
    }
}

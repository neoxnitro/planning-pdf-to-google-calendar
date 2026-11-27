<?php
/**
 * Mini client Google Calendar (compte de service, JWT signé avec openssl, appels REST via curl).
 * Aucune dépendance Composer.
 */
class GoogleCalendar
{
    private const SOURCE_TAG = 'pdf-import';
    private const RETRIES = 4; // nouvelles tentatives sur erreur passagère (0,5 s, 1 s, 2 s, 4 s)

    private string $token;
    private string $email;

    public function __construct(string $keyFile, private string $calendarId, private string $timeZone)
    {
        if (!is_readable($keyFile)) {
            throw new RuntimeException("Clé du compte de service introuvable : $keyFile");
        }
        $key = json_decode(file_get_contents($keyFile), true);
        if (empty($key['client_email']) || empty($key['private_key'])) {
            throw new RuntimeException('Fichier de clé invalide (client_email / private_key manquants).');
        }
        $this->email = $key['client_email'];
        $this->token = $this->fetchToken($key['client_email'], $key['private_key']);
    }

    public static function serviceAccountEmail(string $keyFile): ?string
    {
        if (!is_readable($keyFile)) {
            return null;
        }
        return json_decode(file_get_contents($keyFile), true)['client_email'] ?? null;
    }

    private function fetchToken(string $email, string $privateKey): string
    {
        $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $now = time();
        $header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $b64(json_encode([
            'iss' => $email,
            'scope' => 'https://www.googleapis.com/auth/calendar.events',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        if (!openssl_sign("$header.$claims", $sig, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('Signature JWT impossible (clé privée invalide ?).');
        }
        $res = $this->http('POST', 'https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => "$header.$claims." . $b64($sig),
        ], false);
        return $res['access_token'];
    }

    /** Appel API avec nouvelles tentatives sur les erreurs passagères. Le code HTTP est dans l'exception. */
    private function http(string $method, string $url, ?array $body = null, bool $auth = true): array
    {
        for ($attempt = 0; ; $attempt++) {
            [$code, $data, $raw] = $this->send($method, $url, $body, $auth);
            if ($code < 400) {
                return $data;
            }
            $reason = $data['error']['errors'][0]['reason'] ?? '';
            // Surcharge, quota par seconde, et 404 en écriture juste après un partage
            // (l'accès met quelques minutes à être connu de tous les serveurs Google).
            $transient = $code >= 500 || $code === 429
                || ($code === 403 && str_contains($reason, 'RateLimit'))
                || ($code === 404 && $auth && $method !== 'GET');
            if ($transient && $attempt < self::RETRIES) {
                usleep((2 ** $attempt) * 500_000 + random_int(0, 250_000));
                continue;
            }
            throw new RuntimeException($this->errorMessage($method, $url, $code, $reason, $data, $raw), $code);
        }
    }

    private function send(string $method, string $url, ?array $body, bool $auth): array
    {
        $ch = curl_init($url);
        $headers = [];
        if ($auth) {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }
        if ($body !== null) {
            if ($auth) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            } else {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body));
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException("Erreur réseau : $err");
        }
        return [$code, $raw === '' ? [] : (json_decode($raw, true) ?? []), $raw];
    }

    private function errorMessage(string $method, string $url, int $code, string $reason, array $data, string $raw): string
    {
        $msg = $data['error']['message'] ?? $data['error_description'] ?? $raw;
        if (str_contains($url, '/calendars/')) {
            if ($code === 404 && $method === 'GET') {
                $msg = "calendrier introuvable pour le compte de service. Partage le calendrier avec {$this->email} "
                    . "(Google Agenda → paramètres du calendrier → Partager avec des personnes → « Modifier les événements »).";
            } elseif ($code === 403 && $method !== 'GET' && !str_contains($reason, 'RateLimit')) {
                $msg = "le compte de service peut voir le calendrier mais pas le modifier. Donne-lui le droit « Modifier les événements » ($msg)";
            }
        }
        return "Google API ($code, $method) : $msg";
    }

    private function base(): string
    {
        return 'https://www.googleapis.com/calendar/v3/calendars/' . rawurlencode($this->calendarId) . '/events';
    }

    /**
     * Événements sur la plage [from, to] (dates Y-m-d incluses).
     * $onlyImported = true : seulement ceux créés par cette app.
     */
    public function listEvents(string $from, string $to, bool $onlyImported = true): array
    {
        $tz = new DateTimeZone($this->timeZone);
        $timeMin = (new DateTimeImmutable($from, $tz))->format(DATE_RFC3339);
        $timeMax = (new DateTimeImmutable($to, $tz))->modify('+1 day')->format(DATE_RFC3339);

        $items = [];
        $pageToken = null;
        do {
            $q = http_build_query(array_filter([
                'timeMin' => $timeMin,
                'timeMax' => $timeMax,
                'privateExtendedProperty' => $onlyImported ? 'source=' . self::SOURCE_TAG : null,
                'singleEvents' => 'true',
                'orderBy' => 'startTime',
                'maxResults' => 2500,
                'pageToken' => $pageToken,
            ]));
            $res = $this->http('GET', $this->base() . '?' . $q);
            array_push($items, ...($res['items'] ?? []));
            $pageToken = $res['nextPageToken'] ?? null;
        } while ($pageToken);

        return $items;
    }

    /**
     * Met le calendrier en accord avec $events sur la plage [from, to] :
     *  1. les événements identiques déjà présents ne sont pas touchés ;
     *  2. ceux qui manquent sont ajoutés ;
     *  3. ensuite seulement, les anciens imports qui ne sont plus dans le PDF sont supprimés.
     * Ajouter avant de supprimer : en cas d'erreur à mi-chemin, il ne manque jamais un shift.
     * Les événements créés à la main ne sont jamais touchés.
     */
    public function sync(array $events, string $from, string $to): array
    {
        $existing = [];
        foreach ($this->listEvents($from, $to) as $item) {
            $existing[$this->fingerprint($item)][] = $item['id'];
        }

        $created = $unchanged = 0;
        foreach ($events as $e) {
            $body = $this->toBody($e);
            $fp = $this->fingerprint($body);
            if (!empty($existing[$fp])) {
                array_shift($existing[$fp]); // déjà là, identique : on le garde
                $unchanged++;
                continue;
            }
            $this->http('POST', $this->base(), $body);
            $created++;
        }

        // Ce qui reste : anciens horaires qui ne sont plus dans le PDF (ou doublons)
        $deleted = $failed = 0;
        foreach ($existing as $ids) {
            foreach ($ids as $id) {
                try {
                    $this->http('DELETE', $this->base() . '/' . rawurlencode($id));
                    $deleted++;
                } catch (RuntimeException $ex) {
                    match ($ex->getCode()) {
                        410 => $deleted++,  // déjà supprimé
                        404 => $failed++,   // toujours refusé après les nouvelles tentatives : à refaire
                        default => throw $ex,
                    };
                }
            }
        }

        return ['created' => $created, 'deleted' => $deleted, 'unchanged' => $unchanged, 'failed' => $failed];
    }

    private function toBody(array $e): array
    {
        $body = [
            'summary' => $e['title'],
            'description' => $e['details'],
            'location' => $e['location'] ?? '',
            'extendedProperties' => ['private' => ['source' => self::SOURCE_TAG]],
            'transparency' => $e['allDay'] ? 'transparent' : 'opaque',
        ];
        if ($e['allDay']) {
            $body['start'] = ['date' => $e['date']];
            $body['end'] = ['date' => (new DateTimeImmutable($e['date']))->modify('+1 day')->format('Y-m-d')];
        } else {
            $body['start'] = ['dateTime' => $e['start'], 'timeZone' => $this->timeZone];
            $body['end'] = ['dateTime' => $e['end'], 'timeZone' => $this->timeZone];
        }
        return $body;
    }

    /** Empreinte comparable entre un événement à créer et un événement renvoyé par l'API. */
    private function fingerprint(array $ev): string
    {
        $when = function (array $t): string {
            if (isset($t['date'])) {
                return $t['date'];
            }
            // L'API renvoie l'heure avec décalage (ex. ...Z) ; on compare des instants.
            $tz = new DateTimeZone($t['timeZone'] ?? $this->timeZone);
            return (string) (new DateTimeImmutable($t['dateTime'], $tz))->getTimestamp();
        };
        return implode('|', [
            $ev['summary'] ?? '', $when($ev['start']), $when($ev['end']),
            $ev['location'] ?? '', $ev['description'] ?? '',
        ]);
    }
}

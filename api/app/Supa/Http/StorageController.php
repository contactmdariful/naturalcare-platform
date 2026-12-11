<?php

namespace App\Supa\Http;

use App\Supa\Ctx;
use App\Supa\Jwt;
use App\Supa\Rpc\Base;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Supabase-Storage-compatible object API on the local disk
 * (storage/app/objects/<bucket>/<path>, outside the web root), covering what
 * supabase-js uses: upload / update / remove / list / createSignedUrl(s) / move / copy and
 * the public + signed + authenticated GET routes.
 *
 * Access mirrors the original storage.objects policies: writes, lists and authenticated reads
 * need staff (or service_role); the 6 buckets are all site content that the public pages already
 * exposed through long-lived signed URLs, so GET .../object/public/... serves them anonymously.
 */
class StorageController
{
    private const UNSAFE = ['html', 'htm', 'xhtml', 'js', 'mjs', 'xml', 'php', 'phtml', 'phar', 'shtml', 'svgz'];

    private const MIME = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav',
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'csv' => 'text/csv', 'json' => 'application/json',
        'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf',
    ];

    public static function root(): string
    {
        return storage_path('app/objects');
    }

    /** @return array<string,array{limit:?int}> */
    private static function buckets(): array
    {
        return config('supa.storage.buckets');
    }

    private static function err(string $status, string $error, string $message, int $http = 400)
    {
        return Respond::json(['statusCode' => $status, 'error' => $error, 'message' => $message], $http);
    }

    private static function denied()
    {
        return self::err('403', 'Unauthorized', 'new row violates row-level security policy', 403);
    }

    private static function canStaff(Ctx $c): bool
    {
        return $c->role === 'service_role' || ($c->role === 'authenticated' && $c->uid && Base::isStaff($c->uid));
    }

    /** Validated object key or null (no traversal, no empty/dot segments, no control chars). */
    private static function cleanKey(string $key): ?string
    {
        $key = trim($key, '/');
        if ($key === '' || strlen($key) > 1000 || preg_match('/[\x00-\x1f\\\\]/', $key)) {
            return null;
        }
        foreach (explode('/', $key) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return null;
            }
        }

        return $key;
    }

    private static function file(string $bucket, string $key): string
    {
        return self::root().'/'.$bucket.'/'.$key;
    }

    private static function mime(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($ext, self::UNSAFE, true)) {
            return 'application/octet-stream';
        }
        if (isset(self::MIME[$ext])) {
            return self::MIME[$ext];
        }
        $m = is_file($path) ? @mime_content_type($path) : false;
        if ($m && (str_starts_with($m, 'image/') || str_starts_with($m, 'video/') || str_starts_with($m, 'audio/') || $m === 'application/pdf')) {
            return $m;
        }

        return 'application/octet-stream';
    }

    private static function meta(string $path): array
    {
        $size = (int) filesize($path);
        $mt = gmdate('Y-m-d\TH:i:s.000\Z', (int) filemtime($path));

        return [
            'eTag' => '"'.md5($size.'-'.filemtime($path)).'"', 'size' => $size, 'mimetype' => self::mime($path),
            'cacheControl' => 'max-age=3600', 'lastModified' => $mt, 'contentLength' => $size, 'httpStatusCode' => 200,
        ];
    }

    private static function sign(string $bucket, string $key, int $ttl): string
    {
        $token = Jwt::encode(['iss' => 'storage', 'url' => $bucket.'/'.$key, 'iat' => time(), 'exp' => time() + max(1, $ttl)]);

        return '/object/sign/'.$bucket.'/'.$key.'?token='.$token;
    }

    // ------------------------------------------------------------------ writes

    public function upload(Request $r, string $bucket, string $path)
    {
        return $this->store($r, $bucket, $path, false);
    }

    public function update(Request $r, string $bucket, string $path)
    {
        return $this->store($r, $bucket, $path, true);
    }

    private function store(Request $r, string $bucket, string $path, bool $replace)
    {
        $c = Ctx::current();
        if (! self::canStaff($c)) {
            return self::denied();
        }
        if (! isset(self::buckets()[$bucket])) {
            return self::err('404', 'Bucket not found', 'Bucket not found', 404);
        }
        $key = self::cleanKey($path);
        if ($key === null) {
            return self::err('400', 'InvalidKey', 'Invalid key');
        }
        $dest = self::file($bucket, $key);
        $exists = is_file($dest);
        $upsert = strtolower((string) $r->header('x-upsert')) === 'true';
        if ($replace && ! $exists) {
            return self::err('404', 'not_found', 'Object not found', 404);
        }
        if (! $replace && $exists && ! $upsert) {
            return self::err('409', 'Duplicate', 'The resource already exists', 400);
        }
        if (is_dir($dest)) {
            return self::err('409', 'Duplicate', 'The resource already exists', 400);
        }

        // FormData from storage-js carries the file under an empty field name (PHP indexes it as 0);
        // otherwise the raw request body is the object.
        $files = array_values($r->allFiles());
        $limit = self::buckets()[$bucket]['limit'] ?? null;
        $dir = dirname($dest);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return self::err('500', 'InternalError', 'Could not create storage folder', 500);
        }
        $tmp = $dest.'.part'.bin2hex(random_bytes(4));
        if ($files && $files[0] instanceof \Illuminate\Http\UploadedFile) {
            $f = $files[0];
            if (! $f->isValid()) {
                return self::err('400', 'InvalidUpload', 'Upload failed: '.$f->getErrorMessage());
            }
            if ($limit !== null && $f->getSize() > $limit) {
                return self::err('413', 'Payload too large', 'The object exceeded the maximum allowed size', 413);
            }
            copy($f->getRealPath(), $tmp);
        } else {
            $body = $r->getContent();
            if ($body === '' ) {
                return self::err('400', 'InvalidRequest', 'No file provided DBG '.json_encode(['ct' => strtok((string) $r->header('content-type'), ';'), 'cl' => $r->header('content-length'), 'files' => $_FILES, 'post' => array_keys($_POST), 'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'umf' => ini_get('upload_max_filesize'), 'fu' => ini_get('file_uploads')]));
            }
            if ($limit !== null && strlen($body) > $limit) {
                return self::err('413', 'Payload too large', 'The object exceeded the maximum allowed size', 413);
            }
            file_put_contents($tmp, $body);
        }
        rename($tmp, $dest);

        return Respond::json(['Id' => sha1($bucket.'/'.$key), 'Key' => $bucket.'/'.$key], 200);
    }

    public function remove(Request $r, string $bucket, ?string $path = null)
    {
        $c = Ctx::current();
        if (! self::canStaff($c)) {
            return self::denied();
        }
        if (! isset(self::buckets()[$bucket])) {
            return self::err('404', 'Bucket not found', 'Bucket not found', 404);
        }
        $keys = $path !== null ? [$path] : (array) ($r->json('prefixes') ?? []);
        $out = [];
        foreach ($keys as $k) {
            $key = is_string($k) ? self::cleanKey($k) : null;
            $f = $key ? self::file($bucket, $key) : null;
            if ($f && is_file($f) && @unlink($f)) {
                $out[] = ['name' => $key, 'bucket_id' => $bucket, 'id' => sha1($bucket.'/'.$key)];
            }
        }
        if ($path !== null) {
            return $out ? Respond::json(['message' => 'Successfully deleted'], 200) : self::err('404', 'not_found', 'Object not found', 404);
        }

        return Respond::json($out, 200);
    }

    public function move(Request $r)
    {
        return $this->transfer($r, true);
    }

    public function copy(Request $r)
    {
        return $this->transfer($r, false);
    }

    private function transfer(Request $r, bool $move)
    {
        $c = Ctx::current();
        if (! self::canStaff($c)) {
            return self::denied();
        }
        $sb = (string) $r->json('bucketId');
        $db = (string) ($r->json('destinationBucket') ?: $sb);
        $sk = self::cleanKey((string) $r->json('sourceKey'));
        $dk = self::cleanKey((string) $r->json('destinationKey'));
        if (! isset(self::buckets()[$sb], self::buckets()[$db]) || ! $sk || ! $dk) {
            return self::err('400', 'InvalidRequest', 'Invalid bucket or key');
        }
        $src = self::file($sb, $sk);
        $dst = self::file($db, $dk);
        if (! is_file($src)) {
            return self::err('404', 'not_found', 'Object not found', 404);
        }
        if (is_file($dst)) {
            return self::err('409', 'Duplicate', 'The resource already exists', 400);
        }
        @mkdir(dirname($dst), 0775, true);
        $move ? rename($src, $dst) : copy($src, $dst);

        return Respond::json($move ? ['message' => 'Successfully moved'] : ['Key' => $db.'/'.$dk], 200);
    }

    // ------------------------------------------------------------------ list / sign

    public function list(Request $r, string $bucket)
    {
        $c = Ctx::current();
        if (! self::canStaff($c)) {
            return Respond::json([], 200); // RLS hides everything from non-staff
        }
        if (! isset(self::buckets()[$bucket])) {
            return self::err('404', 'Bucket not found', 'Bucket not found', 404);
        }
        $prefix = trim((string) ($r->json('prefix') ?? ''), '/');
        if ($prefix !== '' && self::cleanKey($prefix) === null) {
            return Respond::json([], 200);
        }
        $limit = max(1, min(1000, (int) ($r->json('limit') ?? 100)));
        $offset = max(0, (int) ($r->json('offset') ?? 0));
        $search = strtolower((string) ($r->json('search') ?? ''));
        $col = (string) ($r->json('sortBy.column') ?? 'name');
        $desc = strtolower((string) ($r->json('sortBy.order') ?? 'asc')) === 'desc';

        $dir = self::root().'/'.$bucket.($prefix !== '' ? '/'.$prefix : '');
        $items = [];
        if (is_dir($dir)) {
            foreach (scandir($dir) as $n) {
                if ($n === '.' || $n === '..' || str_contains($n, '.part')) {
                    continue;
                }
                if ($search !== '' && ! str_contains(strtolower($n), $search)) {
                    continue;
                }
                $p = $dir.'/'.$n;
                if (is_dir($p)) {
                    $items[] = ['name' => $n, 'id' => null, 'updated_at' => null, 'created_at' => null, 'last_accessed_at' => null, 'metadata' => null, '_t' => 0];
                } else {
                    $t = gmdate('Y-m-d\TH:i:s.000\Z', (int) filemtime($p));
                    $items[] = ['name' => $n, 'id' => sha1($bucket.'/'.($prefix !== '' ? $prefix.'/' : '').$n), 'updated_at' => $t, 'created_at' => $t, 'last_accessed_at' => $t, 'metadata' => self::meta($p), '_t' => (int) filemtime($p)];
                }
            }
        }
        usort($items, function ($a, $b) use ($col, $desc) {
            $cmp = in_array($col, ['created_at', 'updated_at', 'last_accessed_at'], true) ? $a['_t'] <=> $b['_t'] : strcmp($a['name'], $b['name']);

            return $desc ? -$cmp : $cmp;
        });
        $items = array_map(function ($i) { unset($i['_t']); return $i; }, array_slice($items, $offset, $limit));

        return Respond::json($items, 200);
    }

    public function signOne(Request $r, string $bucket, string $path)
    {
        $c = Ctx::current();
        if (! self::canStaff($c)) {
            return self::err('404', 'not_found', 'Object not found', 400);
        }
        $key = self::cleanKey($path);
        if (! isset(self::buckets()[$bucket]) || ! $key || ! is_file(self::file($bucket, $key))) {
            return self::err('404', 'not_found', 'Object not found', 400);
        }
        $ttl = (int) ($r->json('expiresIn') ?? 3600);

        return Respond::json(['signedURL' => self::sign($bucket, $key, $ttl)], 200);
    }

    public function signMany(Request $r, string $bucket)
    {
        $c = Ctx::current();
        $ttl = (int) ($r->json('expiresIn') ?? 3600);
        $out = [];
        foreach ((array) ($r->json('paths') ?? []) as $p) {
            $key = is_string($p) && self::canStaff($c) && isset(self::buckets()[$bucket]) ? self::cleanKey($p) : null;
            if ($key && is_file(self::file($bucket, $key))) {
                $out[] = ['error' => null, 'path' => $p, 'signedURL' => self::sign($bucket, $key, $ttl)];
            } else {
                $out[] = ['error' => 'Either the object does not exist or you do not have access to it', 'path' => $p, 'signedURL' => null];
            }
        }

        return Respond::json($out, 200);
    }

    // ------------------------------------------------------------------ reads

    public function readPublic(Request $r, string $bucket, string $path)
    {
        $pub = config('supa.storage.public_buckets');
        if (! isset(self::buckets()[$bucket]) || ! in_array($bucket, $pub, true)) {
            return self::err('404', 'not_found', 'Bucket not found', 400);
        }

        return $this->serve($r, $bucket, $path, true);
    }

    public function readSigned(Request $r, string $bucket, string $path)
    {
        $claims = Jwt::decode((string) $r->query('token'), $e);
        if ($claims === null || ($claims['iss'] ?? null) !== 'storage' || ($claims['url'] ?? null) !== $bucket.'/'.trim($path, '/')) {
            return self::err('400', 'InvalidJWT', 'jwt malformed or expired', 400);
        }

        return $this->serve($r, $bucket, $path, true);
    }

    public function readAuth(Request $r, string $bucket, string $path)
    {
        if (! self::canStaff(Ctx::current())) {
            return self::err('404', 'not_found', 'Object not found', 400);
        }

        return $this->serve($r, $bucket, $path, false);
    }

    private function serve(Request $r, string $bucket, string $path, bool $cache)
    {
        $key = self::cleanKey($path);
        $f = $key ? self::file($bucket, $key) : null;
        if (! $f || ! is_file($f)) {
            return self::err('404', 'not_found', 'Object not found', 400);
        }
        $mime = self::mime($f);
        $resp = new BinaryFileResponse($f, 200, [
            'Content-Type' => $mime,
            'Cache-Control' => $cache ? 'public, max-age=3600' : 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src data:; style-src 'unsafe-inline'; sandbox",
            'Access-Control-Allow-Origin' => '*',
        ], false, null, true, true);
        $inline = str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/') || $mime === 'application/pdf';
        $resp->setContentDisposition($inline ? ResponseHeaderBag::DISPOSITION_INLINE : ResponseHeaderBag::DISPOSITION_ATTACHMENT, basename($f));
        $resp->prepare($r);

        return $resp;
    }
}

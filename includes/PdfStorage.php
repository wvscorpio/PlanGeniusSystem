<?php
declare(strict_types=1);

/**
 * PdfStorage - keeps uploaded PDFs in Supabase Storage so they survive
 * Render restarts/redeploys (Render's disk is temporary).
 *
 * Required environment variables (Render > Environment):
 *   SUPABASE_URL               e.g. https://abcdefgh.supabase.co
 *   SUPABASE_SERVICE_ROLE_KEY  Supabase > Project Settings > API Keys > service_role (secret!)
 *   SUPABASE_STORAGE_BUCKET    optional, defaults to "pdfs" (create it as a PRIVATE bucket)
 *
 * If these are not set (e.g. on localhost), isEnabled() returns false and
 * the system keeps using the local uploads/ folder exactly as before.
 */
final class PdfStorage
{
    private string $baseUrl;
    private string $serviceKey;
    private string $bucket;

    public function __construct()
    {
        $this->baseUrl = rtrim(self::env('SUPABASE_URL'), '/');
        $this->serviceKey = self::env('SUPABASE_SERVICE_ROLE_KEY');
        $this->bucket = self::env('SUPABASE_STORAGE_BUCKET') ?: 'pdfs';
    }

    public function isEnabled(): bool
    {
        return $this->baseUrl !== '' && $this->serviceKey !== '' && function_exists('curl_init');
    }

    /** Upload a local file to "<bucket>/<objectPath>". Returns true on success. */
    public function upload(string $localPath, string $objectPath): bool
    {
        if (!$this->isEnabled() || !is_file($localPath)) {
            return false;
        }

        $body = file_get_contents($localPath);
        if ($body === false) {
            return false;
        }

        [$status, $response] = $this->request(
            'POST',
            '/storage/v1/object/' . rawurlencode($this->bucket) . '/' . $this->encodePath($objectPath),
            $body,
            ['Content-Type: application/pdf', 'x-upsert: true']
        );

        if ($status >= 200 && $status < 300) {
            return true;
        }

        error_log('PlanGenius PdfStorage upload failed (' . $status . '): ' . substr((string)$response, 0, 300));
        return false;
    }

    /** Create a short-lived signed URL for a private object, or null on failure. */
    public function signedUrl(string $objectPath, int $expiresInSeconds = 300): ?string
    {
        if (!$this->isEnabled()) {
            return null;
        }

        [$status, $response] = $this->request(
            'POST',
            '/storage/v1/object/sign/' . rawurlencode($this->bucket) . '/' . $this->encodePath($objectPath),
            json_encode(['expiresIn' => $expiresInSeconds]),
            ['Content-Type: application/json']
        );

        if ($status < 200 || $status >= 300) {
            return null;
        }

        $data = json_decode((string)$response, true);
        $signed = $data['signedURL'] ?? $data['signedUrl'] ?? null;
        if (!is_string($signed) || $signed === '') {
            return null;
        }

        // Supabase returns a path relative to /storage/v1
        return str_starts_with($signed, 'http') ? $signed : $this->baseUrl . '/storage/v1' . $signed;
    }

    /** Delete an object. Missing objects are treated as success. */
    public function delete(string $objectPath): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }

        [$status] = $this->request(
            'DELETE',
            '/storage/v1/object/' . rawurlencode($this->bucket),
            json_encode(['prefixes' => [$objectPath]]),
            ['Content-Type: application/json']
        );

        return ($status >= 200 && $status < 300) || $status === 404;
    }

    private function encodePath(string $objectPath): string
    {
        return implode('/', array_map('rawurlencode', explode('/', ltrim($objectPath, '/'))));
    }

    /** @return array{0:int,1:string|false} */
    private function request(string $method, string $path, ?string $body, array $headers): array
    {
        $ch = curl_init($this->baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge([
                'Authorization: Bearer ' . $this->serviceKey,
                'apikey: ' . $this->serviceKey,
            ], $headers),
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($response === false) {
            error_log('PlanGenius PdfStorage request error: ' . curl_error($ch));
        }
        curl_close($ch);

        return [$status, $response];
    }

    private static function env(string $name): string
    {
        $value = $_ENV[$name] ?? getenv($name);
        return is_string($value) ? trim($value) : '';
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AppException;
use App\Models\Supporter;
use PDO;
use Ramsey\Uuid\Uuid;

/**
 * Támogatók üzleti logikája: validáció, logófeltöltés és karbantartás.
 *
 * Kétféle támogató rögzíthető:
 *   - Cég / szervezet ('company'): név, fokozat, leírás, továbbá opcionális
 *     céglogó és weboldal hivatkozás.
 *   - Magánszemély ('individual'): név, fokozat és opcionális rövid leírás.
 */
class SupporterService
{
    public const TYPE_COMPANY = 'company';
    public const TYPE_INDIVIDUAL = 'individual';

    /** @var array<string, string> Támogatótípusok megjelenő címkéi */
    public const TYPES = [
        self::TYPE_COMPANY => 'Cég',
        self::TYPE_INDIVIDUAL => 'Magánszemély',
    ];

    public const TIER_MAIN = 'main';
    public const TIER_FEATURED = 'featured';
    public const TIER_SUPPORTER = 'supporter';

    /** @var array<string, string> Támogatási fokozatok megjelenő címkéi */
    public const TIERS = [
        self::TIER_MAIN => 'Főtámogató',
        self::TIER_FEATURED => 'Kiemelt támogató',
        self::TIER_SUPPORTER => 'Támogató',
    ];

    /** Engedélyezett logó képformátumok: MIME => kiterjesztés */
    public const ALLOWED_LOGO_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    public const MAX_LOGO_BYTES = 5 * 1024 * 1024; // 5 MB
    public const LOGO_MAX_EDGE = 600;

    private const NAME_MAX = 160;
    private const DESCRIPTION_MAX = 600;
    private const URL_MAX = 500;
    private const LOGO_DIR = 'uploads/supporters';

    private Supporter $supporterModel;
    private string $publicPath;

    public function __construct(
        private PDO $db,
        ?string $publicPath = null,
        private ?ImageService $imageService = null
    ) {
        $this->supporterModel = new Supporter($db);
        $this->publicPath = rtrim($publicPath ?? dirname(__DIR__, 2) . '/public', '/\\');
        $this->imageService = $imageService ?? new ImageService();
    }

    /**
     * Támogatók listája, opcionálisan típusra szűrve.
     *
     * Érvénytelen szűrőérték esetén a teljes listát adja vissza, így egy
     * elírt query paraméter nem okoz üres oldalt vagy hibát.
     *
     * @return array<array<string, mixed>>
     */
    public function getAll(?string $type = null): array
    {
        if ($type !== null && !isset(self::TYPES[$type])) {
            $type = null;
        }

        return $this->supporterModel->findAll($type);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getById(string $id): ?array
    {
        return $this->supporterModel->findById($id);
    }

    /**
     * Darabszámok összesítése (összes, cégek, magánszemélyek).
     *
     * @return array{total:int, companies:int, individuals:int}
     */
    public function getSummary(): array
    {
        return $this->supporterModel->summary();
    }

    /**
     * Új támogató létrehozása.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $logoFile A $_FILES['logo'] eleme
     * @return string Az új támogató azonosítója
     * @throws AppException
     */
    public function create(array $data, ?array $logoFile = null): string
    {
        $values = $this->prepareValues($data);
        $logoPath = null;

        if ($values['type'] === self::TYPE_COMPANY && $this->hasUploadedFile($logoFile)) {
            $logoPath = $this->storeLogo($logoFile);
        }

        $id = Uuid::uuid4()->toString();

        $this->supporterModel->create(
            $id,
            $values['name'],
            $values['type'],
            $values['tier'],
            $values['description'],
            $values['websiteUrl'],
            $logoPath,
            $values['sortOrder']
        );

        return $id;
    }

    /**
     * Meglévő támogató módosítása.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $logoFile A $_FILES['logo'] eleme
     * @throws AppException
     */
    public function update(string $id, array $data, ?array $logoFile = null): void
    {
        $existing = $this->supporterModel->findById($id);

        if ($existing === null) {
            throw AppException::notFound('A támogató nem található');
        }

        $values = $this->prepareValues($data);
        $currentLogo = $existing['logo_path'] ?? null;
        $newLogoPath = $currentLogo;
        $removeLogo = !empty($data['removeLogo']);

        if ($values['type'] === self::TYPE_INDIVIDUAL) {
            // Magánszemélyhez nem tartozik céglogó: típusváltáskor a korábbi fájlt is töröljük
            $newLogoPath = null;
        } elseif ($this->hasUploadedFile($logoFile)) {
            $newLogoPath = $this->storeLogo($logoFile);
        } elseif ($removeLogo) {
            $newLogoPath = null;
        }

        $this->supporterModel->update(
            $id,
            $values['name'],
            $values['type'],
            $values['tier'],
            $values['description'],
            $values['websiteUrl'],
            $newLogoPath,
            $values['sortOrder']
        );

        // Ha a régi logó lecserélődött vagy törlődött, eltávolítjuk a lemezről
        if ($currentLogo !== null && $currentLogo !== '' && $currentLogo !== $newLogoPath) {
            $this->deleteLogoFile($currentLogo);
        }
    }

    /**
     * Támogató törlése a feltöltött logófájllal együtt.
     *
     * @throws AppException
     */
    public function delete(string $id): void
    {
        $existing = $this->supporterModel->findById($id);

        if ($existing === null) {
            throw AppException::notFound('A támogató nem található');
        }

        $this->supporterModel->delete($id);

        if (!empty($existing['logo_path'])) {
            $this->deleteLogoFile((string) $existing['logo_path']);
        }
    }

    /**
     * Űrlapadatok ellenőrzése és normalizálása.
     *
     * @param array<string, mixed> $data
     * @return array{name:string, type:string, tier:string, description:?string, websiteUrl:?string, sortOrder:int}
     * @throws AppException
     */
    private function prepareValues(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            throw AppException::validationError('A támogató nevének megadása kötelező');
        }

        if (mb_strlen($name) > self::NAME_MAX) {
            throw AppException::validationError(
                'A támogató neve legfeljebb ' . self::NAME_MAX . ' karakter lehet'
            );
        }

        $type = trim((string) ($data['type'] ?? self::TYPE_COMPANY));

        if (!isset(self::TYPES[$type])) {
            throw AppException::validationError('Érvénytelen támogatótípus');
        }

        $tier = trim((string) ($data['tier'] ?? self::TIER_SUPPORTER));

        if (!isset(self::TIERS[$tier])) {
            throw AppException::validationError('Érvénytelen támogatási fokozat');
        }

        $description = $this->resolveDescription($data['description'] ?? null);

        // Weboldal cím csak cégeknél/szervezeteknél értelmezett
        $websiteUrl = $type === self::TYPE_COMPANY
            ? $this->resolveWebsiteUrl($data['websiteUrl'] ?? null)
            : null;

        $sortOrder = $this->resolveSortOrder($data['sortOrder'] ?? null);

        return [
            'name' => $name,
            'type' => $type,
            'tier' => $tier,
            'description' => $description,
            'websiteUrl' => $websiteUrl,
            'sortOrder' => $sortOrder,
        ];
    }

    /**
     * @throws AppException
     */
    private function resolveDescription(mixed $raw): ?string
    {
        $text = trim((string) ($raw ?? ''));

        if ($text === '') {
            return null;
        }

        // Vezérlőkarakterek eltávolítása a sortörések megtartásával
        $text = (string) preg_replace("/\r\n?/", "\n", $text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > self::DESCRIPTION_MAX) {
            throw AppException::validationError(
                'A leírás legfeljebb ' . self::DESCRIPTION_MAX . ' karakter lehet'
            );
        }

        return $text;
    }

    /**
     * @throws AppException
     */
    private function resolveWebsiteUrl(mixed $raw): ?string
    {
        $url = trim((string) ($raw ?? ''));

        if ($url === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $url) !== 1) {
            throw AppException::validationError(
                'A weboldal címét http:// vagy https:// kezdettel add meg'
            );
        }

        if (mb_strlen($url) > self::URL_MAX) {
            throw AppException::validationError(
                'A weboldal címe túl hosszú (legfeljebb ' . self::URL_MAX . ' karakter)'
            );
        }

        return $url;
    }

    private function resolveSortOrder(mixed $raw): int
    {
        $rawStr = trim((string) ($raw ?? ''));

        if ($rawStr === '') {
            return 0;
        }

        if (!preg_match('/^-?\d+$/', $rawStr)) {
            throw AppException::validationError('A sorrendszám csak egész szám lehet');
        }

        return max(-9999, min(9999, (int) $rawStr));
    }

    /**
     * Érkezett-e feltöltendő fájl.
     *
     * @param array<string, mixed>|null $file
     */
    private function hasUploadedFile(?array $file): bool
    {
        if ($file === null || $file === []) {
            return false;
        }

        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        return $error !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * Céglogó ellenőrzése és mentése.
     *
     * @param array<string, mixed> $file
     * @return string Webgyökértől relatív elérési út (pl. /uploads/supporters/uuid.png)
     * @throws AppException
     */
    private function storeLogo(array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($error !== UPLOAD_ERR_OK) {
            throw AppException::validationError(match ($error) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'A logó fájl túl nagy (legfeljebb 5 MB).',
                UPLOAD_ERR_PARTIAL => 'A logó feltöltése megszakadt, próbáld újra.',
                default => 'A logó feltöltése nem sikerült.',
            });
        }

        $tmpName = (string) ($file['tmp_name'] ?? '');

        if ($tmpName === '' || !is_readable($tmpName)) {
            throw AppException::validationError('A feltöltött logófájl nem olvasható.');
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_LOGO_BYTES) {
            throw AppException::validationError('A logó legfeljebb 5 MB lehet.');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            throw new AppException('A fájltípus nem ellenőrizhető', AppException::SERVER_ERROR);
        }

        $mime = finfo_file($finfo, $tmpName);
        finfo_close($finfo);

        $mime = $mime !== false ? $mime : 'application/octet-stream';
        $extension = self::ALLOWED_LOGO_TYPES[$mime] ?? null;

        if ($extension === null) {
            throw AppException::validationError(
                'Nem támogatott képformátum. Használható: JPEG, PNG, GIF, WebP.'
            );
        }

        $imageInfo = @getimagesize($tmpName);

        if ($imageInfo === false) {
            throw AppException::validationError('A fájl nem értelmezhető képként.');
        }

        $absoluteDir = $this->publicPath . '/' . self::LOGO_DIR;

        if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
            throw new AppException('A feltöltési könyvtár nem hozható létre', AppException::SERVER_ERROR);
        }

        $filename = Uuid::uuid4()->toString() . '.' . $extension;
        $absolutePath = $absoluteDir . '/' . $filename;

        // Nagyobb JPEG/PNG logók arányos lekicsinyítése, hogy a kártyákon gyorsan töltődjenek
        $resized = false;
        if (
            in_array($mime, ['image/jpeg', 'image/png'], true)
            && max((int) $imageInfo[0], (int) $imageInfo[1]) > self::LOGO_MAX_EDGE
            && $this->imageService !== null
        ) {
            $resized = $this->imageService->createResized($tmpName, $absolutePath, self::LOGO_MAX_EDGE);
            if ($resized && !is_uploaded_file($tmpName)) {
                @unlink($tmpName);
            }
        }

        if (!$resized && !$this->moveUploadedFile($tmpName, $absolutePath)) {
            throw new AppException('A logó mentése nem sikerült', AppException::SERVER_ERROR);
        }

        @chmod($absolutePath, 0644);

        return '/' . self::LOGO_DIR . '/' . $filename;
    }

    protected function moveUploadedFile(string $from, string $to): bool
    {
        if (is_uploaded_file($from)) {
            return move_uploaded_file($from, $to);
        }

        return rename($from, $to);
    }

    private function deleteLogoFile(string $relativePath): void
    {
        $normalized = '/' . ltrim($relativePath, '/');

        // Védelem: csak a saját feltöltési mappán belül törlünk fájlt
        if (!str_starts_with($normalized, '/' . self::LOGO_DIR . '/')) {
            return;
        }

        $absolute = $this->publicPath . $normalized;

        if (is_file($absolute)) {
            @unlink($absolute);
        }
    }
}

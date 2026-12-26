<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controllers\SupporterController;
use App\Core\AppException;
use App\Services\SupporterService;
use Tests\TestCase;

class SupporterServiceTest extends TestCase
{
    private string $tempPublicDir;
    private SupporterService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempPublicDir = sys_get_temp_dir() . '/billiard_supporters_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempPublicDir, 0755, true);

        $this->service = new SupporterService($this->db, $this->tempPublicDir);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempPublicDir);
        parent::tearDown();
    }

    public function testCreateCompanyAndIndividualAndOrderByTierAndSortOrder(): void
    {
        $this->service->create([
            'name' => 'Zöld Magánszemély',
            'type' => SupporterService::TYPE_INDIVIDUAL,
            'tier' => SupporterService::TIER_SUPPORTER,
            'description' => 'Klubtag támogatása',
            'websiteUrl' => 'https://ez-nem-mentodik-el.hu',
            'sortOrder' => '0',
        ]);

        $this->service->create([
            'name' => 'Alfa Építő Kft.',
            'type' => SupporterService::TYPE_COMPANY,
            'tier' => SupporterService::TIER_MAIN,
            'description' => 'A szezon főtámogatója',
            'websiteUrl' => 'https://alfaepito.hu',
            'sortOrder' => '2',
        ]);

        $this->service->create([
            'name' => 'Béta Kereskedelmi Bt.',
            'type' => SupporterService::TYPE_COMPANY,
            'tier' => SupporterService::TIER_FEATURED,
            'websiteUrl' => 'https://betabt.hu',
            'sortOrder' => '1',
        ]);

        $all = $this->service->getAll();
        $this->assertCount(3, $all);

        // Rendezés: Főtámogató -> Kiemelt támogató -> Támogató
        $this->assertSame('Alfa Építő Kft.', $all[0]['name']);
        $this->assertSame('Béta Kereskedelmi Bt.', $all[1]['name']);
        $this->assertSame('Zöld Magánszemély', $all[2]['name']);

        // Magánszemélynél a weboldal nem kerül mentésre
        $this->assertNull($all[2]['website_url']);
        $this->assertSame('https://alfaepito.hu', $all[0]['website_url']);

        $summary = $this->service->getSummary();
        $this->assertSame(['total' => 3, 'companies' => 2, 'individuals' => 1], $summary);

        // Típus szerinti szűrés
        $this->assertCount(2, $this->service->getAll(SupporterService::TYPE_COMPANY));
        $this->assertCount(1, $this->service->getAll(SupporterService::TYPE_INDIVIDUAL));
    }

    public function testLogoUploadReplaceAndDeleteLifecycle(): void
    {
        $tmpPng1 = $this->createTempPng();
        $id = $this->service->create(
            [
                'name' => 'Logós Cég Kft.',
                'type' => SupporterService::TYPE_COMPANY,
                'tier' => SupporterService::TIER_MAIN,
            ],
            [
                'tmp_name' => $tmpPng1,
                'size' => filesize($tmpPng1),
                'error' => UPLOAD_ERR_OK,
            ]
        );

        $created = $this->service->getById($id);
        $this->assertNotNull($created);
        $this->assertNotEmpty($created['logo_path']);

        $firstLogoAbs = $this->tempPublicDir . $created['logo_path'];
        $this->assertFileExists($firstLogoAbs);

        // Csere új logóra: a régi fájl törlődik
        $tmpPng2 = $this->createTempPng();
        $this->service->update(
            $id,
            [
                'name' => 'Logós Cég Kft.',
                'type' => SupporterService::TYPE_COMPANY,
                'tier' => SupporterService::TIER_MAIN,
            ],
            [
                'tmp_name' => $tmpPng2,
                'size' => filesize($tmpPng2),
                'error' => UPLOAD_ERR_OK,
            ]
        );

        $updated = $this->service->getById($id);
        $this->assertFileDoesNotExist($firstLogoAbs);
        $secondLogoAbs = $this->tempPublicDir . $updated['logo_path'];
        $this->assertFileExists($secondLogoAbs);

        // Támogató törlésekor a logó is törlődik a lemezről
        $this->service->delete($id);
        $this->assertNull($this->service->getById($id));
        $this->assertFileDoesNotExist($secondLogoAbs);
    }

    public function testValidationRejectsJavascriptUrl(): void
    {
        $this->expectException(AppException::class);

        $this->service->create([
            'name' => 'Hibás URL Kft.',
            'type' => SupporterService::TYPE_COMPANY,
            'tier' => SupporterService::TIER_SUPPORTER,
            'websiteUrl' => 'javascript:alert(1)',
        ]);
    }

    public function testPublicControllerRendersUnifiedListWithTypeAndTierBadges(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }

        $this->service->create([
            'name' => 'Okány-Bau Kft.',
            'type' => SupporterService::TYPE_COMPANY,
            'tier' => SupporterService::TIER_MAIN,
            'description' => 'Főtámogatónk',
            'websiteUrl' => 'https://okanybau.example.com',
        ]);

        $this->service->create([
            'name' => 'Nagy Péter',
            'type' => SupporterService::TYPE_INDIVIDUAL,
            'tier' => SupporterService::TIER_SUPPORTER,
            'description' => 'Egyéni támogató',
        ]);

        $_GET = [];
        ob_start();
        (new SupporterController())->index();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('<title>Támogatók - Okányi Biliárd Klub</title>', $html);
        $this->assertStringContainsString('Okány-Bau Kft.', $html);
        $this->assertStringContainsString('Nagy Péter', $html);
        $this->assertStringContainsString('Főtámogató', $html);
        $this->assertStringContainsString('Cég', $html);
        $this->assertStringContainsString('Magánszemély', $html);
        $this->assertStringContainsString('okanybau.example.com', $html);
    }

    public function testSupportersModuleCanBeToggledInSettings(): void
    {
        $this->assertTrue(supportersEnabled());

        $this->setSupportersEnabled(false);
        $this->assertFalse(supportersEnabled());

        $this->setSupportersEnabled(true);
        $this->assertTrue(supportersEnabled());
    }

    private function createTempPng(): string
    {
        $path = $this->tempPublicDir . '/tmp_' . bin2hex(random_bytes(4)) . '.png';
        $img = imagecreatetruecolor(32, 32);
        imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}

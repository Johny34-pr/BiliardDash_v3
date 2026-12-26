<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\EmailService;

/**
 * Hamis küldő a tesztekhez.
 *
 * Az EmailService leszármazottja, így bárhol átadható, ahol a valódi
 * szolgáltatást várják. Csak a send()-et írja felül: a sendToMany(), a
 * sendRegistrationConfirmation() és a sendPasswordResetNotice() a szülőben
 * a $this->send()-et hívja, ezért ezek is ide futnak be, a wrapHtml() pedig
 * a valódi burkolatot adja.
 *
 * Minden hívást rögzít (címzett, tárgy, HTML). A címek alapértelmezésben
 * sikeresek; a failAddress()-szel megadott címek hibát adnak vissza, és a
 * getLastError() a megadott hibaszöveget adja, ahogy a valódi küldő tenné.
 */
class FakeMailer extends EmailService
{
    /** Alapértelmezett hibaszöveg, ha a teszt nem ad meg sajátot */
    public const DEFAULT_ERROR = 'Hamis küldési hiba';

    /** @var list<array{to:string, subject:string, html:string}> */
    private array $calls = [];

    /** @var array<string,string> kisbetűs cím => hibaszöveg */
    private array $failures = [];

    /**
     * A szülő privát lastError mezője nem érhető el, ezért saját példány
     * tartja a legutóbbi hibát.
     */
    private ?string $fakeLastError = null;

    /**
     * @param array<string,string|null> $failures cím => hibaszöveg (null esetén DEFAULT_ERROR)
     */
    public function __construct(array $failures = [])
    {
        // Érvényes 'log' beállítás, hogy a szülő ne jelezzen beállítási
        // hibát; a send() felülírása miatt a napló soha nem íródik.
        parent::__construct([
            'transport' => 'log',
            'host' => '',
            'port' => 0,
            'username' => '',
            'password' => '',
            'encryption' => '',
            'from_address' => 'teszt@example.com',
            'from_name' => 'Teszt',
            'log_path' => '',
        ]);

        foreach ($failures as $address => $error) {
            $this->failAddress((string) $address, $error);
        }
    }

    /**
     * A megadott címre küldés hibát ad vissza.
     */
    public function failAddress(string $address, ?string $error = null): void
    {
        $this->failures[self::normalize($address)] = $error ?? self::DEFAULT_ERROR;
    }

    public function send(string $to, string $subject, string $html): bool
    {
        $this->calls[] = ['to' => $to, 'subject' => $subject, 'html' => $html];

        $error = $this->failures[self::normalize($to)] ?? null;
        $this->fakeLastError = $error;

        return $error === null;
    }

    public function getLastError(): ?string
    {
        return $this->fakeLastError;
    }

    /**
     * @return list<array{to:string, subject:string, html:string}>
     */
    public function getCalls(): array
    {
        return $this->calls;
    }

    public function callCount(): int
    {
        return count($this->calls);
    }

    /**
     * A hívások címzettjei a hívás sorrendjében (ismétlődéssel együtt).
     *
     * @return list<string>
     */
    public function recipients(): array
    {
        return array_column($this->calls, 'to');
    }

    /**
     * A rögzített hívások és a legutóbbi hiba törlése; a hibás címek
     * beállítása megmarad.
     */
    public function reset(): void
    {
        $this->calls = [];
        $this->fakeLastError = null;
    }

    private static function normalize(string $address): string
    {
        return strtolower(trim($address));
    }
}

<?php

namespace App\Support;

use App\Models\VolunteerPerson;

/**
 * Finds people who are probably the same person.
 *
 * Same first and last name, and the same email. A missing email on either side counts as a match,
 * a different one does not: families and clubs share names or addresses.
 *
 * @template T
 */
class VolunteerPersonMatcher
{
    /** @var array<string, list<array{email: ?string, item: T}>> */
    private array $byName = [];

    /** @return self<VolunteerPerson> */
    public static function forPartner(int $regionalPartner): self
    {
        $matcher = new self;
        VolunteerPerson::query()
            ->where('regional_partner', $regionalPartner)
            ->orderBy('id')
            ->get()
            ->each(fn (VolunteerPerson $person) => $matcher->add(
                $person->first_name,
                $person->last_name,
                $person->email,
                $person,
            ));

        return $matcher;
    }

    /** @param T $item */
    public function add(?string $firstName, ?string $lastName, ?string $email, mixed $item): void
    {
        $this->byName[$this->nameKey($firstName, $lastName)][] = ['email' => $this->normalize($email), 'item' => $item];
    }

    /** @return list<T> */
    public function find(?string $firstName, ?string $lastName, ?string $email): array
    {
        $email = $this->normalize($email);
        $matches = array_filter(
            $this->byName[$this->nameKey($firstName, $lastName)] ?? [],
            fn (array $entry) => $email === null || $entry['email'] === null || $entry['email'] === $email,
        );

        return array_values(array_column($matches, 'item'));
    }

    private function nameKey(?string $firstName, ?string $lastName): string
    {
        return $this->normalize($firstName)."\n".$this->normalize($lastName);
    }

    private function normalize(?string $value): ?string
    {
        $value = mb_strtolower(trim((string) $value));

        return $value === '' ? null : $value;
    }
}

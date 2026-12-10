<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class MemberSearch
{
    /**
     * Restrict a member query to IDs matching a forgiving member ID or name search.
     * The cloned query should already contain the dashboard's status filters.
     *
     * @return list<int>
     */
    public function matchingIds(Builder $query, string $search): array
    {
        $tokens = $this->tokens($search);
        $memberIdSearch = mb_strtolower($search, 'UTF-8');

        $query->where(function ($candidateQuery) use ($memberIdSearch, $tokens): void {
            $candidateQuery->whereRaw('LOWER(members.member_id) LIKE ?', ['%'.$memberIdSearch.'%']);

            if ($tokens === []) {
                return;
            }

            $candidateQuery->orWhere(function ($nameQuery) use ($tokens): void {
                foreach ($tokens as $token) {
                    $fragments = $this->candidateFragments($token);
                    $nameQuery->where(function ($fragmentQuery) use ($fragments): void {
                        foreach ($fragments as $index => $fragment) {
                            $method = $index === 0 ? 'whereRaw' : 'orWhereRaw';
                            $fragmentQuery->{$method}('LOWER(members.name) LIKE ?', ['%'.$fragment.'%']);
                        }
                    });
                }
            });
        });

        $candidates = $query
            ->reorder()
            ->select(['members.id', 'members.member_id', 'members.name'])
            ->toBase()
            ->get();

        return $candidates
            ->filter(fn ($member): bool => $this->matchesMemberId($member->member_id, $search)
                || $this->matchesName($member->name, $tokens))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function tokens(string $value): array
    {
        $normalized = mb_strtolower($value, 'UTF-8');
        $normalized = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $normalized) ?? '';
        $tokens = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($tokens));
    }

    /** @return list<string> */
    private function candidateFragments(string $token): array
    {
        $characters = preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $length = count($characters);

        if ($length < 4) {
            return [$token];
        }

        $fragments = [];
        for ($index = 0; $index < $length - 1; $index++) {
            $fragments[] = $characters[$index].$characters[$index + 1];
        }

        return array_values(array_unique($fragments));
    }

    private function matchesMemberId(string $memberId, string $search): bool
    {
        return str_contains(mb_strtolower($memberId, 'UTF-8'), mb_strtolower($search, 'UTF-8'));
    }

    /** @param list<string> $searchTokens */
    private function matchesName(string $name, array $searchTokens): bool
    {
        if ($searchTokens === []) {
            return false;
        }

        $nameTokens = $this->tokens($name);
        if (count($searchTokens) > count($nameTokens)) {
            return false;
        }

        usort($searchTokens, static fn (string $left, string $right): int => mb_strlen($right, 'UTF-8') <=> mb_strlen($left, 'UTF-8'));
        $usedNameTokens = [];

        foreach ($searchTokens as $searchToken) {
            $bestIndex = null;
            $bestScore = INF;

            foreach ($nameTokens as $index => $nameToken) {
                if (isset($usedNameTokens[$index])) {
                    continue;
                }

                $score = $this->tokenMatchScore($searchToken, $nameToken);
                if ($score !== null && $score < $bestScore) {
                    $bestScore = $score;
                    $bestIndex = $index;
                }
            }

            if ($bestIndex === null) {
                return false;
            }

            $usedNameTokens[$bestIndex] = true;
        }

        return true;
    }

    private function tokenMatchScore(string $searchToken, string $nameToken): ?float
    {
        if ($searchToken === $nameToken) {
            return 0.0;
        }

        $searchLength = mb_strlen($searchToken, 'UTF-8');
        $nameLength = mb_strlen($nameToken, 'UTF-8');
        if ($searchLength >= 3 && $nameLength >= 3
            && (str_contains($nameToken, $searchToken) || str_contains($searchToken, $nameToken))) {
            return 0.2;
        }

        if (min($searchLength, $nameLength) < 4) {
            return null;
        }

        $distance = $this->unicodeLevenshtein($searchToken, $nameToken);
        $maximumDistance = max(1, (int) floor(min($searchLength, $nameLength) * 0.25));

        return $distance <= $maximumDistance ? 0.5 + $distance / max($searchLength, $nameLength) : null;
    }

    private function unicodeLevenshtein(string $left, string $right): int
    {
        $leftCharacters = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $rightCharacters = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $previousRow = range(0, count($rightCharacters));

        foreach ($leftCharacters as $leftIndex => $leftCharacter) {
            $currentRow = [$leftIndex + 1];
            foreach ($rightCharacters as $rightIndex => $rightCharacter) {
                $currentRow[] = min(
                    $currentRow[$rightIndex] + 1,
                    $previousRow[$rightIndex + 1] + 1,
                    $previousRow[$rightIndex] + ($leftCharacter === $rightCharacter ? 0 : 1),
                );
            }
            $previousRow = $currentRow;
        }

        return $previousRow[count($rightCharacters)];
    }
}

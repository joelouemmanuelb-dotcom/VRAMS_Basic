<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MemberImportOperationStore
{
    private const CLEAR_CONFIRMATION_LIFETIME_MINUTES = 30;

    public function issueClearConfirmation(int $registerVersion): string
    {
        $token = (string) Str::uuid();
        $now = now();

        DB::transaction(function () use ($token, $registerVersion, $now): void {
            DB::table('member_import_operations')
                ->where('operation', 'clear')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->delete();

            DB::table('member_import_operations')->insert([
                'operation_key' => $this->operationKey($token, 'clear'),
                'preview_token' => $token,
                'operation' => 'clear',
                'member_id' => null,
                'decision' => null,
                'register_version' => $registerVersion,
                'expires_at' => $now->copy()->addMinutes(self::CLEAR_CONFIRMATION_LIFETIME_MINUTES),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        return $token;
    }

    public function consumeClearConfirmation(string $token, int $registerVersion): bool
    {
        $operationKey = $this->operationKey($token, 'clear');
        $confirmation = DB::table('member_import_operations')
            ->where('operation_key', $operationKey)
            ->where('operation', 'clear')
            ->lockForUpdate()
            ->first();

        if ($confirmation === null) {
            return false;
        }

        $isValid = $confirmation->register_version !== null
            && (int) $confirmation->register_version === $registerVersion
            && $confirmation->expires_at !== null
            && now()->lt($confirmation->expires_at);

        DB::table('member_import_operations')
            ->where('operation_key', $operationKey)
            ->delete();

        return $isValid;
    }

    public function claimReplacement(string $previewToken): bool
    {
        return $this->claim($previewToken, 'replacement');
    }

    public function claimDuplicateDecision(
        string $previewToken,
        string $memberId,
        string $decision,
    ): bool {
        return $this->claim($previewToken, 'duplicate', $memberId, $decision);
    }

    /**
     * @return array<string, string>
     */
    public function duplicateDecisions(string $previewToken): array
    {
        return DB::table('member_import_operations')
            ->where('preview_token', $previewToken)
            ->where('operation', 'duplicate')
            ->pluck('decision', 'member_id')
            ->all();
    }

    public function duplicateDecision(string $previewToken, string $memberId): ?string
    {
        $decision = DB::table('member_import_operations')
            ->where('operation_key', $this->operationKey($previewToken, 'duplicate', $memberId))
            ->value('decision');

        return is_string($decision) ? $decision : null;
    }

    private function claim(
        string $previewToken,
        string $operation,
        ?string $memberId = null,
        ?string $decision = null,
    ): bool {
        $now = now();

        return DB::table('member_import_operations')->insertOrIgnore([
            'operation_key' => $this->operationKey($previewToken, $operation, $memberId),
            'preview_token' => $previewToken,
            'operation' => $operation,
            'member_id' => $memberId,
            'decision' => $decision,
            'created_at' => $now,
            'updated_at' => $now,
        ]) === 1;
    }

    private function operationKey(
        string $previewToken,
        string $operation,
        ?string $memberId = null,
    ): string {
        return hash('sha256', $previewToken."\0".$operation."\0".($memberId ?? ''));
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OrganizationalUnit;
use App\Support\HR\OfficeHeads;
use App\Support\HR\Signatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

/**
 * Who signs TRAINS's certificates today, with the e-signature each saved in
 * IMIS: the head of the ORD (Completion) and the head of HRD (Certification,
 * Appearance). TRAINS prints it on certificates of online trainings only.
 *
 * It takes no user id on purpose: the token must never be a way to collect
 * other employees' signatures.
 */
class TimsSignatoriesController extends Controller
{
    public function __invoke(OfficeHeads $heads): JsonResponse
    {
        return response()->json(['data' => [
            'director' => $this->headOf('ORD', $heads),
            'hrd_chief' => $this->headOf('HRD', $heads),
        ]])->header('Cache-Control', 'private, no-store');
    }

    /** @return array{id: int, fname: string, lname: string, position: string, signature: string|null}|null */
    private function headOf(string $code, OfficeHeads $heads): ?array
    {
        $user = $heads->of(OrganizationalUnit::query()->where('code', $code)->value('id'));

        return $user === null ? null : [
            'id' => $user->id,
            'fname' => (string) $user->first_name,
            'lname' => (string) $user->last_name,
            'position' => (string) $user->position,
            'signature' => Signatures::exists($user->signature_path)
                ? base64_encode((string) Storage::disk(Signatures::DISK)->get($user->signature_path))
                : null,
        ];
    }
}

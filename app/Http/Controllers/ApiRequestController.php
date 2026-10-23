<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\User;

class ApiRequestController extends Controller
{
    public function getUsersApp()
    {
        $hmacUsername = env('TALENTA_HMAC_USERNAME');
        $hmacSecret = env('TALENTA_HMAC_SECRET');

        $baseUrl = 'https://api.mekari.com/v2/talenta/v2/employee';
        $limit = 50;
        $page = 1;

        $superadmins = ['1957224', '3297742', '1355636', '1355589']; // Ridwan, Pak ALbert, Firman, Pak Yoevan
        $defaultPassword = Hash::make('123456789');

        $userData = [];

        do {
            $urlWithParams = $baseUrl . "?limit={$limit}&page={$page}";
            $parsedUrl = parse_url($urlWithParams);
            $path = $parsedUrl['path'] . (isset($parsedUrl['query']) ? '?' . $parsedUrl['query'] : '');

            $date = gmdate('D, d M Y H:i:s') . ' GMT+7';
            $requestLine = "GET {$path} HTTP/1.1";
            $signatureBase = "date: {$date}\n{$requestLine}";
            $digest = base64_encode(hash_hmac('sha256', $signatureBase, $hmacSecret, true));
            $authorizationHeader = 'hmac username="' . $hmacUsername . '", algorithm="hmac-sha256", headers="date request-line", signature="' . $digest . '"';

            $response = Http::withHeaders([
                'Authorization' => $authorizationHeader,
                'Date' => $date,
            ])->timeout(30)->get($urlWithParams);

            if ($response->failed()) {
                Log::error('API request failed (getAllEmployee): ' . $response->body());

                return response()->json(['error' => 'API request failed', 'details' => $response->body()], 500);
            }

            $json = $response->json();
            $employees = $json['data']['employees'] ?? [];

            foreach ($employees as $emp) {
                if ($emp['employment']['organization_id'] == 161167 || $emp['employment']['organization_id'] == 161169 || $emp['user_id'] == 1355589 || $emp['user_id'] == 3297742) {   // divisi HR dan IT

                    $userId = $emp['user_id'];
                    $orgId = $emp['employment']['organization_id'];
                    $jobPositionId = $emp['employment']['job_position_id'];
                    $jobPosition = $emp['employment']['job_position'];

                    if (in_array($userId, $superadmins)) {
                        $role = 'superadmin';
                    } else if ($jobPositionId == 465639) {
                        $role = 'hr manager';
                    } else {
                        $role = 'admin';
                    }

                    if ($emp['personal']['last_name'] == '') {
                        $name = $emp['personal']['first_name'];
                    } else {
                        $name = $emp['personal']['first_name'] . ' ' . $emp['personal']['last_name'];
                    }

                    $userData[] = [
                        'name' => $name,
                        'email' => $emp['personal']['email'],
                        'password' => $defaultPassword,
                        'role' => $role,
                        'job_position_id' => $jobPositionId,
                        'job_position_name' => $jobPosition,
                        'organization_id' => $emp['employment']['organization_id'],
                        'organization_name' => $emp['employment']['organization_name'],
                        'status' => $emp['employment']['status'] == 'Active' ? 1 : 0,
                    ];
                }
            }

            $pagination = $json['data']['pagination'] ?? null;
            $last_page = $pagination['last_page'] ?? 1;
            $page++;
        } while ($page <= $last_page);

        // Transaction bulk updateOrCreate instead of upsert (safeguards against missing unique indexes)
        DB::transaction(function () use ($userData) {
            foreach ($userData as $u) {
                $user = User::firstOrNew(['email' => $u['email']]);
                if (!$user->exists) {
                    $user->password = $u['password'];
                }
                unset($u['password']);
                $user->fill($u);
                if ($user->isDirty()) {
                    $user->save();
                }
            }
        });
    }
}

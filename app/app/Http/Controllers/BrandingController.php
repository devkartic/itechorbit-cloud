<?php

namespace App\Http\Controllers;

use App\Models\OrganizationBranding;
use App\Services\Access;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BrandingController extends Controller
{
    public function index(Request $request): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'branding.view');
        $branding = OrganizationBranding::firstOrCreate(['organization_id' => $org->id])->refresh();

        return Inertia::render('Branding', ['organization' => $org->only('id', 'name'), 'branding' => $branding->only('theme', 'primary_color', 'secondary_color', 'background_color', 'text_color'), 'canUpdate' => app(Access::class)->organization($request->user(), $org, 'branding.update'), 'logoUrl' => $branding->logo_path ? '/organizations/'.$org->id.'/branding/assets/logo' : null, 'faviconUrl' => $branding->favicon_path ? '/organizations/'.$org->id.'/branding/assets/favicon' : null]);
    }

    public function update(Request $request): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'), 'branding.update');
        $data = $request->validate(['theme' => 'required|in:dark,light', 'primary_color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D', 'secondary_color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D', 'background_color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D', 'text_color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D', 'logo' => 'nullable|file|mimes:png,jpg,jpeg,webp|max:2048', 'favicon' => 'nullable|file|mimes:png|max:256']);
        $light = function (string $hex): float {
            $rgb = array_map('hexdec', str_split(substr($hex, 1), 2));
            $values = array_map(function ($v): float {
                $v /= 255;

                return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
            }, $rgb);

            return .2126 * $values[0] + .7152 * $values[1] + .0722 * $values[2];
        };
        $a = $light($data['text_color']);
        $b = $light($data['background_color']);
        if ((max($a, $b) + .05) / (min($a, $b) + .05) < 4.5) {
            throw ValidationException::withMessages(['text_color' => 'Text and background must have at least 4.5:1 contrast.']);
        }
        $branding = OrganizationBranding::firstOrCreate(['organization_id' => $org->id])->refresh();
        $branding->fill(['theme' => $data['theme'], 'primary_color' => $data['primary_color'], 'secondary_color' => $data['secondary_color'], 'background_color' => $data['background_color'], 'text_color' => $data['text_color']]);
        foreach (['logo', 'favicon'] as $kind) {
            if ($request->hasFile($kind)) {
                $file = $request->file($kind);
                $size = getimagesize($file->getRealPath());
                if (! $size || $size[0] > 1024 || $size[1] > 1024) {
                    abort(422, 'Brand image dimensions cannot exceed 1024 pixels.');
                }$branding->{$kind.'_path'} = $file->store('organizations/'.$org->id.'/branding', 'local');
            }
        }
        $branding->save();
        Audit::record($request->user(), $org, 'branding.updated', $org->id);

        return back()->with('status', 'Organization branding updated.');
    }

    public function asset(Request $request, string $organization, string $kind): BinaryFileResponse
    {
        $org = OrganizationController::authorized($request, $organization, 'branding.view');
        abort_unless(in_array($kind, ['logo', 'favicon'], true), 404);
        $branding = OrganizationBranding::where('organization_id', $org->id)->firstOrFail();
        $path = $branding->{$kind.'_path'};
        abort_unless($path && str_starts_with($path, 'organizations/'.$org->id.'/branding/') && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}

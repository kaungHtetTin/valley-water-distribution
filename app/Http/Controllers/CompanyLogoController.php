<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CompanyLogoController extends Controller
{
    public function __invoke(string $filename): BinaryFileResponse
    {
        $path = 'branding/'.$filename;
        abort_unless(Company::query()->oldest('id')->value('logo_path') === $path, 404);

        $file = Storage::disk('public')->path($path);
        abort_unless(is_file($file) && is_readable($file), 404);

        return response()->file($file, [
            'Cache-Control' => 'public, max-age=300',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

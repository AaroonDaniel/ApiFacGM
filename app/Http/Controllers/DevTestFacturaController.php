<?php

namespace App\Http\Controllers;

use Symfony\Component\HttpFoundation\BinaryFileResponse;

class DevTestFacturaController extends Controller
{
    public function __invoke(): BinaryFileResponse
    {
        abort_unless(app()->isLocal(), 404);

        return response()->file(
            resource_path('dev/test-factura.html'),
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }
}
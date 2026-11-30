<?php

namespace App\Http\Controllers;

use App\Actions\BuildAiExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ExportForAiController extends Controller
{
    public function __invoke(Request $request, BuildAiExport $buildAiExport): StreamedResponse
    {
        $today = CarbonImmutable::now();
        $markdown = $buildAiExport->handle($request->user(), $today);

        return response()->streamDownload(function () use ($markdown): void {
            echo $markdown;
        }, "meus-parcelamentos-para-ia-{$today->toDateString()}.md", [
            'Content-Type' => 'text/markdown; charset=UTF-8',
        ]);
    }
}

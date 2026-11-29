<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class UserGuideController extends Controller
{
    public function index(): JsonResponse
    {
        $guides = collect(File::glob(base_path('docs/user-guide-*.md')))
            ->map(function (string $path) {
                $filename = basename($path, '.md');
                $slug = Str::after($filename, 'user-guide-');
                $content = File::get($path);
                $title = $this->extractTitle($content);

                return [
                    'slug' => $slug,
                    'title' => $title,
                    'filename' => $filename,
                ];
            })
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        return response()->json(['data' => $guides]);
    }

    public function show(string $slug): JsonResponse
    {
        $path = base_path("docs/user-guide-{$slug}.md");

        if (! File::exists($path)) {
            throw ApiErrorException::translated(404, 'user_guide.not_found', 'user_guide_api.not_found');
        }

        $content = File::get($path);
        $title = $this->extractTitle($content);

        return response()->json([
            'data' => [
                'slug' => $slug,
                'title' => $title,
                'content' => $content,
            ],
        ]);
    }

    /**
     * Ringkasan panduan untuk panel bantuan halaman: Gambaran Umum + langkah utama.
     */
    public function summary(string $slug): JsonResponse
    {
        $path = base_path("docs/user-guide-{$slug}.md");

        if (! File::exists($path)) {
            throw ApiErrorException::translated(404, 'user_guide.not_found', 'user_guide_api.not_found');
        }

        $content = File::get($path);

        return response()->json([
            'data' => [
                'slug' => $slug,
                'title' => $this->extractTitle($content),
                'summary' => $this->extractSummary($content),
                'steps' => $this->extractSteps($content),
            ],
        ]);
    }

    private function extractTitle(string $content): string
    {
        if (preg_match('/^#\s+(.+)$/m', $content, $matches)) {
            return trim($matches[1]);
        }

        return 'Untitled';
    }

    /**
     * Ambil teks bagian "Gambaran Umum"; bila tidak ada, pakai paragraf pembuka.
     */
    private function extractSummary(string $content): string
    {
        if (preg_match('/^##\s+Gambaran Umum[ \t]*\R(.*?)(?=^##\s|\z)/mis', $content, $matches) === 1) {
            $summary = $this->plainText($matches[1]);

            if ($summary !== '') {
                return $summary;
            }
        }

        if (preg_match('/^#\s+.+?[ \t]*\R(.*?)(?=^##\s|\z)/mis', $content, $matches) === 1) {
            return $this->plainText($matches[1]);
        }

        return '';
    }

    /**
     * Ambil daftar bernomor pertama sebagai langkah utama panduan.
     *
     * @return list<string>
     */
    private function extractSteps(string $content): array
    {
        $items = [];
        $current = null;
        $inList = false;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^\s*\d+\.\s+(.*)$/', $line, $matches) === 1) {
                $inList = true;

                if ($current !== null) {
                    $items[] = $current;
                }

                $current = $matches[1];

                continue;
            }

            if ($inList && $current !== null && preg_match('/^\s{2,}(\S.*)$/', $line, $matches) === 1) {
                $current .= ' ' . $matches[1];

                continue;
            }

            if ($inList) {
                break;
            }
        }

        if ($current !== null) {
            $items[] = $current;
        }

        $steps = array_map(fn (string $item): string => $this->plainText($item), $items);
        $steps = array_filter($steps, fn (string $item): bool => $item !== '');

        return array_slice(array_values($steps), 0, 8);
    }

    /**
     * Ubah markdown ringan menjadi teks biasa.
     */
    private function plainText(string $markdown): string
    {
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $markdown);
        $text = (string) preg_replace('/`([^`]+)`/', '$1', $text);
        $text = (string) preg_replace('/(\*\*|__)(.*?)\1/', '$2', $text);
        $text = (string) preg_replace('/(\*|_)(.*?)\1/', '$2', $text);
        $text = (string) preg_replace('/^#{1,6}\s+/m', '', $text);
        $text = (string) preg_replace('/^\s*\|.*\|\s*$/m', '', $text);
        $text = trim($text);

        if ($text === '') {
            return '';
        }

        $paragraphs = preg_split('/\R{2,}/', $text) ?: [$text];
        $paragraphs = array_map(
            fn (string $paragraph): string => trim((string) preg_replace('/\s+/', ' ', $paragraph)),
            $paragraphs,
        );
        $paragraphs = array_filter($paragraphs, fn (string $paragraph): bool => $paragraph !== '');

        return implode("\n\n", $paragraphs);
    }
}

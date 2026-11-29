<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
     *
     * Bila parameter `section` diisi (anchor heading), ringkasan dan langkah diambil
     * dari bagian tersebut. Section yang tidak ditemukan tetap memakai ringkasan
     * panduan penuh agar rute tanpa pemetaan tidak kehilangan bantuan.
     */
    public function summary(Request $request, string $slug): JsonResponse
    {
        $path = base_path("docs/user-guide-{$slug}.md");

        if (! File::exists($path)) {
            throw ApiErrorException::translated(404, 'user_guide.not_found', 'user_guide_api.not_found');
        }

        $content = File::get($path);
        $section = $request->query('section');
        $section = is_string($section) ? trim($section) : '';
        $sectionContent = $section !== '' ? $this->extractSection($content, $section) : null;

        return response()->json([
            'data' => [
                'slug' => $slug,
                'section' => $section !== '' ? $section : null,
                'title' => $this->extractTitle($content),
                'summary' => $this->resolveSummary($content, $sectionContent),
                'steps' => $sectionContent !== null
                    ? $this->extractSteps($sectionContent)
                    : $this->extractSteps($content),
            ],
        ]);
    }

    private function resolveSummary(string $content, ?string $sectionContent): string
    {
        if ($sectionContent !== null) {
            $sectionSummary = $this->extractSectionSummary($sectionContent);

            if ($sectionSummary !== '') {
                return $sectionSummary;
            }
        }

        return $this->extractSummary($content);
    }

    /**
     * Ambil isi bagian markdown berdasarkan anchor heading level dua.
     */
    private function extractSection(string $content, string $section): ?string
    {
        $lines = preg_split('/\R/', $content) ?: [];
        $capture = false;
        $level = 0;
        $buffer = [];

        foreach ($lines as $line) {
            if (preg_match('/^(#{2,6})\s+(.+?)\s*$/', $line, $matches) === 1) {
                $headingLevel = strlen($matches[1]);

                if (! $capture) {
                    if ($headingLevel === 2 && $this->headingSlug($matches[2]) === $section) {
                        $capture = true;
                        $level = $headingLevel;
                    }

                    continue;
                }

                if ($headingLevel <= $level) {
                    break;
                }
            }

            if ($capture) {
                $buffer[] = $line;
            }
        }

        if (! $capture) {
            return null;
        }

        return trim(implode("\n", $buffer));
    }

    /**
     * Ringkasan bagian: paragraf pertama sebelum daftar, tabel, atau sub-heading.
     */
    private function extractSectionSummary(string $sectionContent): string
    {
        foreach (preg_split('/\R{2,}/', trim($sectionContent)) ?: [] as $block) {
            $block = trim($block);

            if ($block === '' || preg_match('/^(#{1,6}\s|\||[-*]\s|\d+\.\s)/', $block) === 1) {
                continue;
            }

            $summary = $this->plainText($block);

            if ($summary !== '') {
                return $summary;
            }
        }

        return '';
    }

    /**
     * Ubah judul heading menjadi anchor: "1. Laporan Neraca" -> "laporan-neraca".
     */
    private function headingSlug(string $heading): string
    {
        $text = (string) preg_replace('/^\d+[.)]\s*/', '', trim($heading));
        $text = (string) preg_replace('/[^A-Za-z0-9]+/', '-', $text);

        return strtolower(trim($text, '-'));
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

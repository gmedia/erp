<?php

use App\Support\Uploads\AttachmentFilename;

uses()->group('uploads');

test('sanitize removes control characters, quotes and path separators', function (string $name, string $expected) {
    expect(AttachmentFilename::sanitize($name))->toBe($expected);
})->with([
    'plain' => ['Bukti Transfer 01.pdf', 'Bukti Transfer 01.pdf'],
    'header injection' => ["a.pdf\r\nSet-Cookie: x=1", 'a.pdf_Set-Cookie: x=1'],
    'path traversal' => ['../../etc/passwd.pdf', '_.._etc_passwd.pdf'],
    'windows path' => ['C:\\memo.pdf', 'C:_memo.pdf'],
    'right-to-left override' => ["memo\u{202E}fdp.exe", 'memo_fdp.exe'],
    'only dots' => [' .. ', 'attachment'],
    'empty' => ['', 'attachment'],
]);

test('content disposition stays valid for names that transliterate badly', function (string $name) {
    expect(AttachmentFilename::contentDisposition($name))
        ->toStartWith('attachment; filename=')
        ->toMatch('/\A[\x20-\x7E]+\z/');
})->with(['½.pdf', '100%.pdf', '／etc／passwd.pdf', '発票.pdf', "\xFF\xFE.pdf", '🧾']);

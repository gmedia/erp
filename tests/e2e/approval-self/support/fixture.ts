import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';

/**
 * Data khusus satu run spec self-approval (#858). Setiap run membuat flow,
 * aset, dan permintaan sendiri dengan kode unik, lalu menghapus hanya id itu
 * di afterAll. Tidak menyentuh pipeline atau flow demo.
 */
export type SelfApprovalFixture = {
    assetId: number;
    assetUlid: string;
    assetName: string;
    approvalRequestId: number;
    approvalFlowId: number;
    adminId: number;
};

function resolvePhpRunner(): { command: string; baseArgs: string[] } {
    const candidates = [
        process.env.PLAYWRIGHT_PHP_BINARY,
        process.env.PHP_BINARY,
        'php',
        '/usr/bin/php',
    ].filter((c): c is string => Boolean(c && c.trim()));

    const unavailable: string[] = [];

    for (const candidate of candidates) {
        try {
            execFileSync(candidate, ['-v'], { stdio: 'ignore' });
            return { command: candidate, baseArgs: ['artisan'] };
        } catch (error) {
            unavailable.push(
                `${candidate} (${error instanceof Error ? error.message : String(error)})`,
            );
        }
    }

    if (existsSync('vendor/bin/sail')) {
        return { command: './vendor/bin/sail', baseArgs: ['artisan'] };
    }

    throw new Error(
        `Unable to resolve artisan runner. Tried: ${unavailable.join('; ')}`,
    );
}

function runArtisanTinker(php: string): string {
    const runner = resolvePhpRunner();
    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        {
            encoding: 'utf8',
            maxBuffer: 16 * 1024 * 1024,
        },
    );
}

function extractJson<T>(raw: string): T {
    const line = raw
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(
            `Fixture did not print JSON. Output: ${raw.slice(0, 500)}`,
        );
    }

    return JSON.parse(line) as T;
}

export function createSelfApprovalFixture(
    adminEmail: string,
    token: string,
): SelfApprovalFixture {
    const code = `SA-${token}`;
    const name = `Aset Persetujuan Mandiri ${token}`;

    const php = [
        `$admin = \\App\\Models\\User::where('email', '${adminEmail}')->firstOrFail();`,
        `\\Illuminate\\Support\\Facades\\Auth::setUser($admin);`,
        `$flow = \\App\\Models\\ApprovalFlow::create([`,
        `    'name' => '${code}', 'code' => '${code}', 'approvable_type' => \\App\\Models\\Asset::class,`,
        `    'description' => 'E2E self-approval fixture', 'is_active' => true, 'conditions' => null,`,
        `    'created_by' => $admin->id,`,
        `]);`,
        `$step = \\App\\Models\\ApprovalFlowStep::create([`,
        `    'approval_flow_id' => $flow->id, 'step_order' => 1, 'name' => 'Persetujuan ${code}',`,
        `    'approver_type' => 'user', 'approver_user_id' => $admin->id, 'required_action' => 'approve',`,
        `    'can_reject' => true,`,
        `]);`,
        `$asset = \\App\\Models\\Asset::factory()->create([`,
        `    'name' => '${name}', 'status' => 'active',`,
        `]);`,
        `$request = app(\\App\\Actions\\Approvals\\TriggerApprovalAction::class)`,
        `    ->execute($asset, ['flow_code' => '${code}']);`,
        `if ($request === null) { throw new \\RuntimeException('TriggerApprovalAction returned null'); }`,
        `echo json_encode([`,
        `    'assetId' => $asset->id, 'assetUlid' => $asset->ulid, 'assetName' => $asset->name,`,
        `    'approvalRequestId' => $request->id, 'approvalFlowId' => $flow->id, 'adminId' => $admin->id,`,
        `]) . PHP_EOL;`,
    ].join('\n');

    return extractJson<SelfApprovalFixture>(runArtisanTinker(php));
}

export function destroySelfApprovalFixture(
    f: Pick<
        SelfApprovalFixture,
        'assetId' | 'approvalRequestId' | 'approvalFlowId'
    >,
): void {
    const php = [
        `\\App\\Models\\ApprovalAuditLog::where('approval_request_id', ${f.approvalRequestId})->delete();`,
        `\\App\\Models\\ApprovalRequestStep::where('approval_request_id', ${f.approvalRequestId})->delete();`,
        `\\App\\Models\\ApprovalRequest::where('id', ${f.approvalRequestId})->delete();`,
        `\\App\\Models\\ApprovalFlowStep::where('approval_flow_id', ${f.approvalFlowId})->delete();`,
        `\\App\\Models\\ApprovalFlow::where('id', ${f.approvalFlowId})->delete();`,
        `\\App\\Models\\Asset::withTrashed()->where('id', ${f.assetId})->forceDelete();`,
    ].join('\n');

    runArtisanTinker(php);
}

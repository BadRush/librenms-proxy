import fs from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

/**
 * Safely parse JSON text, returning fallback on empty or malformed input.
 */
export function safeJsonParse(raw, fallback) {
    if (typeof raw !== 'string') {
        return fallback;
    }
    const trimmed = raw.trim();
    if (trimmed === '') {
        return fallback;
    }
    try {
        return JSON.parse(trimmed);
    } catch {
        const firstBrace = trimmed.indexOf('{');
        const lastBrace = trimmed.lastIndexOf('}');
        if (firstBrace >= 0 && lastBrace > firstBrace) {
            try {
                return JSON.parse(trimmed.slice(firstBrace, lastBrace + 1));
            } catch {
                return fallback;
            }
        }
        return fallback;
    }
}

/**
 * Parse concatenated JSON objects (stream format produced by `go list -json` and `govulncheck -json`).
 */
export function parseJsonStream(raw) {
    if (typeof raw !== 'string') {
        return [];
    }
    const results = [];
    let depth = 0;
    let inString = false;
    let escaped = false;
    let start = -1;

    for (let i = 0; i < raw.length; i += 1) {
        const ch = raw[i];
        if (inString) {
            if (escaped) {
                escaped = false;
            } else if (ch === '\\') {
                escaped = true;
            } else if (ch === '"') {
                inString = false;
            }
            continue;
        }
        if (ch === '"') {
            inString = true;
            continue;
        }
        if (ch === '{') {
            if (depth === 0) {
                start = i;
            }
            depth += 1;
        } else if (ch === '}') {
            depth -= 1;
            if (depth === 0 && start >= 0) {
                const slice = raw.slice(start, i + 1);
                try {
                    results.push(JSON.parse(slice));
                } catch {
                    // Ignore malformed fragments
                }
                start = -1;
            }
        }
    }

    return results;
}

/**
 * Extract leading numeric major version from a version string (e.g. "v1.2.3" -> 1).
 */
export function parseMajor(version) {
    if (typeof version !== 'string') {
        return null;
    }
    const match = version.trim().match(/^v?(\d+)/);
    return match ? Number.parseInt(match[1], 10) : null;
}

/**
 * Parse `composer outdated --direct --format=json` output.
 */
export function parseComposerOutdated(raw) {
    const data = typeof raw === 'string' ? safeJsonParse(raw, {}) : raw ?? {};
    const installed = Array.isArray(data?.installed) ? data.installed : [];

    const items = [];
    const abandoned = new Map();

    for (const pkg of installed) {
        if (!pkg || typeof pkg.name !== 'string') {
            continue;
        }
        const status = typeof pkg['latest-status'] === 'string' ? pkg['latest-status'] : '';
        const current = String(pkg.version ?? '');
        const latest = String(pkg.latest ?? '');
        const isAbandoned = Boolean(pkg.abandoned);

        if (isAbandoned) {
            abandoned.set(pkg.name, typeof pkg.abandoned === 'string' ? pkg.abandoned : null);
        }

        if (status === 'up-to-date') {
            continue;
        }

        const isMajor = status === 'update-possible' || (() => {
            const cMaj = parseMajor(current);
            const lMaj = parseMajor(latest);
            return cMaj !== null && lMaj !== null && lMaj > cMaj;
        })();

        items.push({
            name: pkg.name,
            current,
            latest,
            status: status || (isMajor ? 'update-possible' : 'semver-safe-update'),
            isMajor,
            abandoned: isAbandoned ? (typeof pkg.abandoned === 'string' ? pkg.abandoned : true) : false,
        });
    }

    return {
        outdated: items,
        majorCount: items.filter((p) => p.isMajor).length,
        abandoned,
    };
}

/**
 * Parse `composer audit --format=json --abandoned=report` output.
 */
export function parseComposerAudit(raw) {
    const data = typeof raw === 'string' ? safeJsonParse(raw, {}) : raw ?? {};
    const advisories = [];
    const abandoned = new Map();

    const rawAdvisories = data?.advisories;
    if (rawAdvisories && typeof rawAdvisories === 'object' && !Array.isArray(rawAdvisories)) {
        for (const [pkgName, list] of Object.entries(rawAdvisories)) {
            if (!Array.isArray(list)) {
                continue;
            }
            for (const adv of list) {
                if (!adv || typeof adv !== 'object') {
                    continue;
                }
                const sev = String(adv.severity ?? 'medium').toLowerCase();
                advisories.push({
                    ecosystem: 'composer',
                    package: pkgName,
                    id: String(adv.cve || adv.advisoryId || 'ADVISORY'),
                    severity: sev,
                    title: String(adv.title ?? 'Security advisory'),
                });
            }
        }
    }

    const rawAbandoned = data?.abandoned;
    if (rawAbandoned && typeof rawAbandoned === 'object' && !Array.isArray(rawAbandoned)) {
        for (const [pkgName, replacement] of Object.entries(rawAbandoned)) {
            abandoned.set(pkgName, typeof replacement === 'string' && replacement.trim() !== '' ? replacement : null);
        }
    }

    return { advisories, abandoned };
}

/**
 * Parse `go list -m -u -json all` output (direct non-main modules only).
 */
export function parseGoOutdated(raw) {
    const modules = typeof raw === 'string' ? parseJsonStream(raw) : (Array.isArray(raw) ? raw : []);
    const items = [];

    for (const mod of modules) {
        if (!mod || typeof mod !== 'object' || mod.Main || mod.Indirect) {
            continue;
        }
        const name = String(mod.Path ?? '');
        const current = String(mod.Version ?? '');
        const latest = String(mod.Update?.Version ?? '');
        if (!name || !latest || current === latest) {
            continue;
        }
        const cMaj = parseMajor(current);
        const lMaj = parseMajor(latest);
        const isMajor = cMaj !== null && lMaj !== null && lMaj > cMaj;

        items.push({
            name,
            current,
            latest,
            isMajor,
        });
    }

    return {
        outdated: items,
        majorCount: items.filter((m) => m.isMajor).length,
    };
}

/**
 * Parse `govulncheck -json ./...` output (only symbol-level findings actually called by the code).
 */
export function parseGoVulncheck(raw) {
    const events = typeof raw === 'string' ? parseJsonStream(raw) : (Array.isArray(raw) ? raw : []);
    const osvMap = new Map();
    const findingIds = new Map();

    for (const evt of events) {
        if (!evt || typeof evt !== 'object') {
            continue;
        }
        if (evt.osv && typeof evt.osv === 'object' && typeof evt.osv.id === 'string') {
            osvMap.set(evt.osv.id, evt.osv);
        }
        if (evt.finding && typeof evt.finding === 'object' && typeof evt.finding.osv === 'string') {
            const id = evt.finding.osv;
            const trace = Array.isArray(evt.finding.trace) ? evt.finding.trace : [];
            const isCalledSymbol = trace.some((t) => t && typeof t.function === 'string' && t.function !== '');
            if (!isCalledSymbol) {
                continue;
            }
            const mod = trace.find((t) => t && typeof t.module === 'string' && t.module !== '')?.module || 'go';
            if (!findingIds.has(id)) {
                findingIds.set(id, mod);
            }
        }
    }

    const advisories = [];
    for (const [id, modName] of findingIds.entries()) {
        const osv = osvMap.get(id);
        const summary = typeof osv?.summary === 'string' && osv.summary.trim() !== ''
            ? osv.summary.trim()
            : 'Go vulnerability finding';
        advisories.push({
            ecosystem: 'go',
            package: modName,
            id,
            severity: 'high',
            title: summary,
        });
    }

    return { advisories };
}

function makeEndpointBadge(label, message, color) {
    return {
        schemaVersion: 1,
        label,
        message,
        color,
        cacheSeconds: 3600,
    };
}

/**
 * Build Shields.io endpoint JSON objects and Markdown summary report.
 */
export function buildBadgesAndSummary(inputs) {
    const composerOutdated = parseComposerOutdated(inputs.composerOutdated);
    const composerAudit = parseComposerAudit(inputs.composerAudit);
    const goOutdated = parseGoOutdated(inputs.goOutdated);
    const goAudit = parseGoVulncheck(inputs.goAudit);

    // Merge abandoned/obsolete Composer packages from both `outdated` and `audit`
    const abandonedMap = new Map(composerOutdated.abandoned);
    for (const [pkg, repl] of composerAudit.abandoned.entries()) {
        if (!abandonedMap.has(pkg) || abandonedMap.get(pkg) === null) {
            abandonedMap.set(pkg, repl);
        }
    }

    const abandonedCount = abandonedMap.size;
    const composerOutCount = composerOutdated.outdated.length;
    const composerMajorCount = composerOutdated.majorCount;

    let composerBadge;
    if (abandonedCount > 0) {
        const msg = composerOutCount > 0
            ? `${abandonedCount} obsolete, ${composerOutCount} outdated`
            : `${abandonedCount} obsolete`;
        composerBadge = makeEndpointBadge('Composer Deps', msg, 'red');
    } else if (composerOutCount === 0) {
        composerBadge = makeEndpointBadge('Composer Deps', 'up to date', 'brightgreen');
    } else if (composerMajorCount > 0) {
        composerBadge = makeEndpointBadge(
            'Composer Deps',
            `${composerOutCount} outdated (${composerMajorCount} major)`,
            'orange',
        );
    } else {
        composerBadge = makeEndpointBadge('Composer Deps', `${composerOutCount} outdated`, 'yellow');
    }

    const goOutCount = goOutdated.outdated.length;
    const goMajorCount = goOutdated.majorCount;
    let goBadge;
    if (goOutCount === 0) {
        goBadge = makeEndpointBadge('Go Deps', 'up to date', 'brightgreen');
    } else if (goMajorCount > 0) {
        goBadge = makeEndpointBadge(
            'Go Deps',
            `${goOutCount} outdated (${goMajorCount} major)`,
            'orange',
        );
    } else {
        goBadge = makeEndpointBadge('Go Deps', `${goOutCount} outdated`, 'yellow');
    }

    const allAdvisories = [...composerAudit.advisories, ...goAudit.advisories];
    const totalHighCrit = allAdvisories.filter(
        (a) => a.severity === 'critical' || a.severity === 'high',
    ).length;
    const totalVulns = allAdvisories.length;

    let securityBadge;
    if (totalVulns === 0) {
        securityBadge = makeEndpointBadge('Security Audit', '0 vulns', 'brightgreen');
    } else if (totalHighCrit > 0) {
        securityBadge = makeEndpointBadge('Security Audit', `${totalHighCrit} high/critical`, 'red');
    } else {
        securityBadge = makeEndpointBadge('Security Audit', `${totalVulns} vulns`, 'yellow');
    }

    const lines = [
        '## Dependency & Security Badge Report',
        '',
        '| Check | Status |',
        '| --- | --- |',
        `| **Composer Deps** | \`${composerBadge.message}\` |`,
        `| **Go Deps** | \`${goBadge.message}\` |`,
        `| **Security Audit** | \`${securityBadge.message}\` |`,
        '',
    ];

    if (abandonedCount > 0) {
        lines.push('### Obsolete / Abandoned Composer Packages', '');
        lines.push('| Package | Suggested Replacement |', '| --- | --- |');
        for (const [pkg, repl] of abandonedMap.entries()) {
            lines.push(`| \`${pkg}\` | ${repl ? `\`${repl}\`` : '_(none)_'} |`);
        }
        lines.push('');
    }

    if (composerOutCount > 0) {
        lines.push('### Outdated Direct Composer Packages', '');
        lines.push('| Package | Current | Latest | Type |', '| --- | --- | --- | --- |');
        for (const pkg of composerOutdated.outdated) {
            lines.push(`| \`${pkg.name}\` | \`${pkg.current}\` | \`${pkg.latest}\` | ${pkg.isMajor ? 'major' : 'minor/patch'} |`);
        }
        lines.push('');
    }

    if (goOutCount > 0) {
        lines.push('### Outdated Direct Go Modules', '');
        lines.push('| Module | Current | Latest | Type |', '| --- | --- | --- | --- |');
        for (const mod of goOutdated.outdated) {
            lines.push(`| \`${mod.name}\` | \`${mod.current}\` | \`${mod.latest}\` | ${mod.isMajor ? 'major' : 'minor/patch'} |`);
        }
        lines.push('');
    }

    if (allAdvisories.length > 0) {
        lines.push('### Security Advisories', '');
        lines.push('| Ecosystem | Package | Severity | ID | Title |', '| --- | --- | --- | --- | --- |');
        for (const adv of allAdvisories) {
            lines.push(`| ${adv.ecosystem} | \`${adv.package}\` | **${adv.severity}** | \`${adv.id}\` | ${adv.title} |`);
        }
        lines.push('');
    }

    return {
        badges: {
            'composer-deps.json': composerBadge,
            'go-deps.json': goBadge,
            'security-audit.json': securityBadge,
        },
        summaryMarkdown: `${lines.join('\n')}\n`,
    };
}

function parseCliArgs(argv) {
    const args = {};
    for (const entry of argv) {
        if (!entry.startsWith('--')) {
            continue;
        }
        const eq = entry.indexOf('=');
        if (eq > 2) {
            args[entry.slice(2, eq)] = entry.slice(eq + 1);
        }
    }
    return args;
}

function readOptionalFile(filePath) {
    if (!filePath || !fs.existsSync(filePath)) {
        return '';
    }
    return fs.readFileSync(filePath, 'utf8');
}

function runCli() {
    const args = parseCliArgs(process.argv.slice(2));
    const outDir = args['out-dir'] || '.badges-out';
    const result = buildBadgesAndSummary({
        composerOutdated: readOptionalFile(args['composer-outdated']),
        composerAudit: readOptionalFile(args['composer-audit']),
        goOutdated: readOptionalFile(args['go-outdated']),
        goAudit: readOptionalFile(args['go-audit']),
    });

    fs.mkdirSync(outDir, { recursive: true });
    for (const [filename, payload] of Object.entries(result.badges)) {
        fs.writeFileSync(path.join(outDir, filename), `${JSON.stringify(payload, null, 2)}\n`, 'utf8');
    }

    if (args.summary) {
        fs.appendFileSync(args.summary, result.summaryMarkdown, 'utf8');
    }

    process.stdout.write(result.summaryMarkdown);
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
    runCli();
}

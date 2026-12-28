import test from 'node:test';
import assert from 'node:assert/strict';
import {
    buildBadgesAndSummary,
    parseGoOutdated,
    parseGoVulncheck,
} from './generate-dep-badges.mjs';

test('produces green badges when Composer, Go, and Security audits are clean', () => {
    const res = buildBadgesAndSummary({
        composerOutdated: JSON.stringify({
            installed: [
                { name: 'symfony/yaml', version: 'v7.2.0', latest: 'v7.2.0', 'latest-status': 'up-to-date' },
            ],
        }),
        composerAudit: JSON.stringify({ advisories: [], abandoned: {} }),
        goOutdated: [
            JSON.stringify({ Path: 'github.com/BadRush/librenms-proxy/agent', Main: true }),
            JSON.stringify({ Path: 'github.com/gosnmp/gosnmp', Version: 'v1.42.1' }),
            JSON.stringify({ Path: 'golang.org/x/sys', Version: 'v0.31.0', Indirect: true, Update: { Version: 'v0.32.0' } }),
        ].join('\n'),
        goAudit: JSON.stringify({ config: { protocol_version: 'v1.0.0' } }),
    });

    assert.equal(res.badges['composer-deps.json'].message, 'up to date');
    assert.equal(res.badges['composer-deps.json'].color, 'brightgreen');
    assert.equal(res.badges['go-deps.json'].message, 'up to date');
    assert.equal(res.badges['go-deps.json'].color, 'brightgreen');
    assert.equal(res.badges['security-audit.json'].message, '0 vulns');
    assert.equal(res.badges['security-audit.json'].color, 'brightgreen');
});

test('flags outdated direct Go modules and ignores indirect modules', () => {
    const raw = [
        JSON.stringify({ Path: 'github.com/BadRush/librenms-proxy/agent', Main: true }),
        JSON.stringify({
            Path: 'github.com/gosnmp/gosnmp',
            Version: 'v1.42.1',
            Update: { Version: 'v1.43.0' },
        }),
        JSON.stringify({
            Path: 'modernc.org/sqlite',
            Version: 'v1.37.0',
            Update: { Version: 'v2.0.0' },
        }),
        JSON.stringify({
            Path: 'golang.org/x/sys',
            Version: 'v0.31.0',
            Indirect: true,
            Update: { Version: 'v0.33.0' },
        }),
    ].join('\n');

    const parsed = parseGoOutdated(raw);
    assert.equal(parsed.outdated.length, 2);
    assert.equal(parsed.majorCount, 1);

    const res = buildBadgesAndSummary({
        composerOutdated: '',
        composerAudit: '',
        goOutdated: raw,
        goAudit: '',
    });
    assert.equal(res.badges['go-deps.json'].message, '2 outdated (1 major)');
    assert.equal(res.badges['go-deps.json'].color, 'orange');
});

test('aggregates Composer and called govulncheck advisories into security badge while ignoring uncalled findings', () => {
    const goAudit = [
        JSON.stringify({
            osv: {
                id: 'GO-2026-0001',
                summary: 'Example Go vulnerability',
            },
        }),
        JSON.stringify({
            osv: {
                id: 'GO-2026-0002',
                summary: 'Uncalled stdlib module finding',
            },
        }),
        JSON.stringify({
            finding: {
                osv: 'GO-2026-0001',
                trace: [{ module: 'github.com/gosnmp/gosnmp', version: 'v1.47.0', function: 'Connect' }],
            },
        }),
        JSON.stringify({
            finding: {
                osv: 'GO-2026-0002',
                trace: [{ module: 'stdlib', version: 'v1.27.5' }],
            },
        }),
    ].join('\n');

    const parsedGo = parseGoVulncheck(goAudit);
    assert.equal(parsedGo.advisories.length, 1);
    assert.equal(parsedGo.advisories[0].id, 'GO-2026-0001');

    const res = buildBadgesAndSummary({
        composerOutdated: '',
        composerAudit: JSON.stringify({
            advisories: {
                'symfony/process': [
                    { cve: 'CVE-2026-9999', severity: 'medium', title: 'Example medium issue' },
                ],
            },
            abandoned: {},
        }),
        goOutdated: '',
        goAudit,
    });

    assert.equal(res.badges['security-audit.json'].message, '1 high/critical');
    assert.equal(res.badges['security-audit.json'].color, 'red');
    assert.match(res.summaryMarkdown, /GO-2026-0001/);
    assert.match(res.summaryMarkdown, /CVE-2026-9999/);
});

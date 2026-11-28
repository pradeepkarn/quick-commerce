// Lists module doc pages whose code has changed since the page was last checked.
//
// Each page in docs/modules/ starts with front matter:
//   covers:     the folders and files it explains
//   verified:   the commit it was last checked against
//
// Usage: npm run docs:stale            (prints the list, always exits 0)
//        npm run docs:stale -- --strict (exits 1 when a page is out of date, for CI)

import { execFileSync } from 'node:child_process'
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'

const dir = 'docs/modules'
const strict = process.argv.includes('--strict')

function git(args) {
    return execFileSync('git', args, { encoding: 'utf8' }).trim()
}

// Reads the small YAML subset the pages use: "key: value" and "key:" followed by "  - item" lines.
function frontMatter(text) {
    const match = text.match(/^---\r?\n([\s\S]*?)\r?\n---/)
    if (!match) return null

    const data = {}
    let listKey = null
    for (const raw of match[1].split(/\r?\n/)) {
        const line = raw.replace(/\s+#.*$/, '')
        const item = line.match(/^\s+-\s+(.+)$/)
        if (item && listKey) {
            data[listKey].push(item[1].trim())
            continue
        }
        const pair = line.match(/^(\w+):\s*(.*)$/)
        if (pair) {
            listKey = pair[2] === '' ? pair[1] : null
            data[pair[1]] = pair[2] === '' ? [] : pair[2].trim()
        }
    }

    return data
}

let stale = 0
let checked = 0

for (const file of readdirSync(dir).filter((f) => f.endsWith('.md')).sort()) {
    const path = join(dir, file)
    const meta = frontMatter(readFileSync(path, 'utf8'))

    if (!meta || !meta.verified || !Array.isArray(meta.covers) || meta.covers.length === 0) {
        console.log(`? ${path}: no "covers" or "verified" in the front matter`)
        stale++
        continue
    }

    checked++
    let log
    try {
        log = git(['log', '--oneline', `${meta.verified}..HEAD`, '--', ...meta.covers])
    } catch {
        console.log(`? ${path}: commit "${meta.verified}" not found`)
        stale++
        continue
    }

    // A commit that changed the code and this page together already updated the page
    const pagePath = path.split('\\').join('/')
    log = log
        .split(/\r?\n/)
        .filter((line) => line !== '')
        .filter((line) => !git(['show', '--name-only', '--format=', line.split(' ')[0]]).split(/\r?\n/).includes(pagePath))
        .join('\n')

    if (log === '') {
        console.log(`✓ ${path}: up to date (checked at ${meta.verified})`)
        continue
    }

    stale++
    const commits = log.split('\n')
    console.log(`✗ ${path}: ${commits.length} change(s) to its code since ${meta.verified}`)
    for (const commit of commits.slice(0, 10)) console.log(`    ${commit}`)
    if (commits.length > 10) console.log(`    … and ${commits.length - 10} more`)
}

console.log(`\n${checked} page(s) checked, ${stale} need a look.`)
if (stale > 0) {
    console.log('Fix the page, then set "verified" in its front matter to the current commit (git rev-parse --short HEAD).')
}

process.exit(strict && stale > 0 ? 1 : 0)

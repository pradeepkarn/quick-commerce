import { defineConfig } from 'vitepress'
import { withMermaid } from 'vitepress-plugin-mermaid'

// Links to source files in the Markdown (../../app/..., ../../tests/...) open the file on GitHub, at the line if given.
// The Markdown stays readable on GitHub and in an editor; only the website rewrites them.
const repo = 'https://github.com/pradeepkarn/shop/blob/master/'

export default withMermaid(
    defineConfig({
        title: 'Khilauna Developer Docs',
        description: 'How the Khilauna marketplace code is built and how each module works',
        lang: 'en-IN',
        cleanUrls: true,
        lastUpdated: true,

        // Internal docs: keep them out of search engines even if the site is reachable
        head: [['meta', { name: 'robots', content: 'noindex, nofollow' }]],

        // Carrier API specs and Postman collections are reference files, not pages
        srcExclude: ['carriers/**'],

        // Source-file links leave the site (see the rewrite below); everything else must resolve
        ignoreDeadLinks: [/^(\.\.\/)+(app|tests|config|database|resources|routes|bootstrap)\//],

        markdown: {
            lineNumbers: true,
            config(md) {
                const defaultRender =
                    md.renderer.rules.link_open ?? ((tokens, idx, options, env, self) => self.renderToken(tokens, idx, options))

                md.renderer.rules.link_open = (tokens, idx, options, env, self) => {
                    const href = tokens[idx].attrGet('href') ?? ''
                    const match = href.match(/^(?:\.\.\/)+((?:app|tests|config|database|resources|routes|bootstrap)\/[^#]*)(?:#L(\d+))?$/)

                    if (match) {
                        tokens[idx].attrSet('href', repo + encodeURI(match[1]) + (match[2] ? `#L${match[2]}` : ''))
                        tokens[idx].attrSet('target', '_blank')
                        tokens[idx].attrSet('rel', 'noopener')
                    }

                    return defaultRender(tokens, idx, options, env, self)
                }
            },
        },

        themeConfig: {
            siteTitle: 'Khilauna Docs',
            search: { provider: 'local' },
            outline: { level: [2, 3], label: 'On this page' },

            editLink: {
                pattern: 'https://github.com/pradeepkarn/shop/edit/master/docs/:path',
                text: 'Edit this page',
            },

            nav: [
                { text: 'Overview', link: '/overview' },
                { text: 'Modules', link: '/modules/orders' },
                { text: 'Specs', link: '/prompts/payments' },
                { text: 'Handoff', link: '/HANDOFF' },
            ],

            sidebar: [
                {
                    text: 'Start here',
                    items: [
                        { text: 'Introduction', link: '/' },
                        { text: 'How the code is organised', link: '/overview' },
                        { text: 'Words used in these docs', link: '/glossary' },
                        { text: 'Keeping the docs up to date', link: '/keeping-docs-updated' },
                        { text: 'Handoff notes', link: '/HANDOFF' },
                    ],
                },
                {
                    text: 'Modules',
                    items: [
                        { text: 'Orders', link: '/modules/orders' },
                        { text: 'Payments', link: '/modules/payments' },
                    ],
                },
                {
                    text: 'Features and runbooks',
                    collapsed: true,
                    items: [
                        { text: 'Personalised products', link: '/personalisation-rules' },
                        { text: 'AI help for sellers', link: '/ai-product-help' },
                        { text: 'Blog', link: '/blog' },
                        { text: 'Lightsail server', link: '/lightsail' },
                        { text: 'Google Shopping feed', link: '/google-shopping' },
                        { text: 'Visitor insights', link: '/visitor-insights' },
                        { text: 'Mobile number login (OTP)', link: '/sms-otp' },
                        { text: 'Continue with Google', link: '/google-login' },
                        { text: 'Brand theme', link: '/brand-theme' },
                        { text: 'Importing originitems.com', link: '/imports/originitems' },
                    ],
                },
                {
                    text: 'Specs',
                    collapsed: true,
                    items: [
                        { text: 'Blog', link: '/prompts/blog' },
                        { text: 'Visitor insights', link: '/prompts/visitor-insights' },
                        { text: 'Developer docs', link: '/prompts/docs' },
                        { text: 'Payments', link: '/prompts/payments' },
                        { text: 'Product declarations', link: '/prompts/product-declarations' },
                        { text: 'Returns phase B', link: '/prompts/returns-phase-b' },
                        { text: 'Search', link: '/prompts/search' },
                        { text: 'SEO admin', link: '/prompts/seo-admin' },
                        { text: 'Support', link: '/prompts/support' },
                    ],
                },
            ],

            footer: {
                message: 'Internal documentation. Written from the code; when they differ, the code wins and the page is fixed.',
            },
        },

        mermaid: { theme: 'neutral' },
    }),
)

(function (wp) {
    'use strict';

    if (!wp || !wp.plugins || !wp.element || !wp.data || !wp.components || !wp.apiFetch) {
        return;
    }

    var PanelComponent =
        (wp.editor && wp.editor.PluginDocumentSettingPanel) ||
        (wp.editPost && wp.editPost.PluginDocumentSettingPanel);

    if (!PanelComponent) {
        return;
    }

    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useCallback = wp.element.useCallback;
    var useSelect = wp.data.useSelect;
    var Button = wp.components.Button;
    var Spinner = wp.components.Spinner;
    var apiFetch = wp.apiFetch;
    var registerPlugin = wp.plugins.registerPlugin;
    var config = window.anchorgeniusInsightsConfig || {};

    function formatPercent(ratio) {
        var num = Number(ratio || 0) * 100;
        if (!isFinite(num)) {
            return '0.0%';
        }
        return num.toFixed(1) + '%';
    }

    function formatPosition(pos) {
        var num = Number(pos || 0);
        if (!isFinite(num) || num <= 0) {
            return '-';
        }
        return num.toFixed(1);
    }

    function metricCard(label, value) {
        return el(
            'div',
            {
                key: label,
                style: {
                    padding: '8px',
                    background: '#f6f7f7',
                    borderRadius: '4px',
                    border: '1px solid #dcdcde',
                },
            },
            el(
                'div',
                { style: { fontSize: '11px', color: '#50575e', marginBottom: '2px' } },
                label
            ),
            el(
                'div',
                { style: { fontSize: '15px', fontWeight: '600', color: '#1d2327' } },
                String(value)
            )
        );
    }

    function AnchorGeniusInsightsPanel() {
        var editorState = useSelect(function (select) {
            var editor = select('core/editor');
            if (!editor) {
                return { postId: 0, postStatus: '' };
            }
            return {
                postId: Number(editor.getCurrentPostId() || 0),
                postStatus: String(editor.getCurrentPostAttribute('status') || ''),
            };
        }, []);

        var postId = editorState.postId;
        var postStatus = editorState.postStatus;

        var state = useState({
            loading: false,
            error: '',
            data: null,
        });
        var view = state[0];
        var setView = state[1];

        var loadInsights = useCallback(
            function (forceRefresh) {
                if (!postId || postStatus !== 'publish') {
                    return;
                }

                setView(function (prev) {
                    return { loading: true, error: '', data: prev.data };
                });

                var path = '/anchorgenius/v1/admin/insights?post_id=' + encodeURIComponent(String(postId));
                if (forceRefresh) {
                    path += '&refresh=1';
                }

                apiFetch({ path: path })
                    .then(function (response) {
                        if (!response || response.ok === false) {
                            setView({
                                loading: false,
                                error: (response && response.message) || 'Could not load AnchorGenius insights.',
                                data: null,
                            });
                            return;
                        }
                        setView({
                            loading: false,
                            error: '',
                            data: response,
                        });
                    })
                    .catch(function () {
                        setView({
                            loading: false,
                            error: 'Could not reach AnchorGenius insights endpoint.',
                            data: null,
                        });
                    });
            },
            [postId, postStatus]
        );

        useEffect(
            function () {
                if (postId && postStatus === 'publish') {
                    loadInsights(false);
                }
            },
            [postId, postStatus, loadInsights]
        );

        var children = [];

        if (!postId || postStatus !== 'publish') {
            children.push(
                el(
                    'p',
                    { key: 'unpublished', style: { marginTop: 0, color: '#50575e' } },
                    'Publish this post to view Search Console and internal link insights.'
                )
            );
        } else if (view.loading && !view.data) {
            children.push(
                el(
                    'div',
                    { key: 'loading', style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                    el(Spinner, { key: 'spinner' }),
                    el('span', { key: 'text' }, 'Loading Search Console insights...')
                )
            );
        } else if (view.error) {
            children.push(
                el(
                    'p',
                    { key: 'err', style: { marginTop: 0, color: '#b32d2e' } },
                    view.error
                )
            );
            children.push(
                el(
                    Button,
                    {
                        key: 'retry',
                        variant: 'secondary',
                        isSmall: true,
                        disabled: view.loading,
                        onClick: function () {
                            loadInsights(true);
                        },
                    },
                    'Retry'
                )
            );
        } else if (view.data) {
            var data = view.data;
            var gsc = data.gsc || {};
            var links = data.internal_links || {};
            var competing = Array.isArray(data.competing_pages) ? data.competing_pages : [];
            var topQueries = Array.isArray(gsc.top_queries) ? gsc.top_queries : [];
            var suggestions = Array.isArray(links.suggestions) ? links.suggestions : [];
            var dashboardUrl = data.dashboard_url || config.dashboardUrl || '';

            if (!data.matched) {
                children.push(
                    el(
                        'p',
                        { key: 'unmatched', style: { marginTop: 0, color: '#50575e' } },
                        'This URL has not been synced in AnchorGenius yet.'
                    )
                );
            } else {
                children.push(
                    el(
                        'div',
                        {
                            key: 'gsc-heading',
                            style: { fontSize: '12px', fontWeight: '600', marginBottom: '6px' },
                        },
                        'Search Console (' + String(gsc.period_days || 28) + 'd)'
                    )
                );

                children.push(
                    el(
                        'div',
                        {
                            key: 'metrics',
                            style: {
                                display: 'grid',
                                gridTemplateColumns: '1fr 1fr',
                                gap: '6px',
                                marginBottom: '12px',
                            },
                        },
                        [
                            metricCard('Clicks', Number(gsc.clicks || 0)),
                            metricCard('Impressions', Number(gsc.impressions || 0)),
                            metricCard('CTR', formatPercent(gsc.ctr)),
                            metricCard('Avg Position', formatPosition(gsc.position)),
                        ]
                    )
                );

                if (topQueries.length > 0) {
                    children.push(
                        el(
                            'div',
                            {
                                key: 'queries-heading',
                                style: { fontSize: '12px', fontWeight: '600', marginBottom: '4px' },
                            },
                            'Top Queries'
                        )
                    );
                    children.push(
                        el(
                            'ul',
                            {
                                key: 'queries-list',
                                style: { margin: '0 0 12px 16px', padding: 0, listStyle: 'disc' },
                            },
                            topQueries.slice(0, 5).map(function (item, idx) {
                                return el(
                                    'li',
                                    { key: 'q-' + idx, style: { marginBottom: '4px', fontSize: '12px' } },
                                    el('strong', { key: 'qt' }, String(item.query || '')),
                                    ' ',
                                    el(
                                        'span',
                                        { key: 'qm', style: { color: '#50575e' } },
                                        '(' +
                                            String(Number(item.clicks || 0)) +
                                            ' clicks, pos ' +
                                            formatPosition(item.position) +
                                            ')'
                                    )
                                );
                            })
                        )
                    );
                }

                if (competing.length > 0) {
                    children.push(
                        el(
                            'div',
                            {
                                key: 'competing-box',
                                style: {
                                    padding: '8px',
                                    marginBottom: '12px',
                                    background: '#fcf9e8',
                                    borderLeft: '3px solid #dba617',
                                    fontSize: '12px',
                                },
                            },
                            el(
                                'div',
                                { key: 'ch', style: { fontWeight: '600', marginBottom: '4px' } },
                                'Competing Pages (' + String(competing.length) + ')'
                            ),
                            el(
                                'ul',
                                { key: 'cl', style: { margin: '0 0 0 14px', padding: 0, listStyle: 'disc' } },
                                competing.slice(0, 3).map(function (page, idx) {
                                    var label = page.title || page.url || 'Competing URL';
                                    var suffix = page.query ? ' (' + page.query + ')' : '';
                                    return el('li', { key: 'c-' + idx }, String(label + suffix));
                                })
                            )
                        )
                    );
                }

                children.push(
                    el(
                        'div',
                        {
                            key: 'links-heading',
                            style: { fontSize: '12px', fontWeight: '600', marginBottom: '4px' },
                        },
                        'Internal Links'
                    )
                );

                children.push(
                    el(
                        'p',
                        { key: 'links-counts', style: { margin: '0 0 8px 0', fontSize: '12px' } },
                        'Incoming: ' +
                            String(Number(links.incoming_count || 0)) +
                            ' | Outgoing: ' +
                            String(Number(links.outgoing_count || 0))
                    )
                );

                if (suggestions.length > 0) {
                    children.push(
                        el(
                            'ul',
                            {
                                key: 'suggestions-list',
                                style: { margin: '0 0 12px 16px', padding: 0, listStyle: 'disc' },
                            },
                            suggestions.slice(0, 4).map(function (sug, idx) {
                                var label = sug.anchor_text || sug.title || sug.target_url || sug.source_url || 'Link suggestion';
                                return el(
                                    'li',
                                    { key: 's-' + idx, style: { marginBottom: '4px', fontSize: '12px' } },
                                    el('code', { key: 'sa' }, String(label)),
                                    sug.reason
                                        ? el('span', { key: 'sr', style: { color: '#50575e' } }, ' - ' + String(sug.reason))
                                        : null
                                );
                            })
                        )
                    );
                }
            }

            var actions = [
                el(
                    Button,
                    {
                        key: 'refresh',
                        variant: 'secondary',
                        isSmall: true,
                        disabled: view.loading,
                        onClick: function () {
                            loadInsights(true);
                        },
                    },
                    view.loading ? 'Refreshing...' : 'Refresh'
                ),
            ];

            if (dashboardUrl) {
                actions.push(
                    el(
                        'a',
                        {
                            key: 'dashboard',
                            href: dashboardUrl,
                            target: '_blank',
                            rel: 'noopener noreferrer',
                            style: { fontSize: '12px', textDecoration: 'none' },
                        },
                        'Open in AnchorGenius'
                    )
                );
            }

            children.push(
                el(
                    'div',
                    {
                        key: 'actions',
                        style: {
                            display: 'flex',
                            alignItems: 'center',
                            gap: '10px',
                            flexWrap: 'wrap',
                            marginTop: '8px',
                        },
                    },
                    actions
                )
            );

            if (config.proposalsUrl) {
                children.push(
                    el(
                        'p',
                        { key: 'inbox-link', style: { margin: '10px 0 0 0', fontSize: '12px' } },
                        el('a', { href: config.proposalsUrl }, 'View SEO Proposals Inbox')
                    )
                );
            }
        }

        return el(
            PanelComponent,
            {
                name: 'anchorgenius-search-insights',
                title: 'AnchorGenius Insights',
                className: 'anchorgenius-insights-panel',
            },
            children
        );
    }

    registerPlugin('anchorgenius-editor-insights', {
        render: AnchorGeniusInsightsPanel,
        icon: 'admin-links',
    });
})(window.wp);

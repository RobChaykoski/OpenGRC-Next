import cytoscape from 'cytoscape'
import fcose from 'cytoscape-fcose'
import dagre from 'cytoscape-dagre'
import * as echarts from 'echarts/core'
import { SankeyChart } from 'echarts/charts'
import { TooltipComponent } from 'echarts/components'
import { CanvasRenderer } from 'echarts/renderers'

cytoscape.use(fcose)
cytoscape.use(dagre)
echarts.use([SankeyChart, TooltipComponent, CanvasRenderer])

const TYPE_STYLE = {
    data_asset: { color: '#2563eb', shape: 'round-rectangle' },
    application: { color: '#7c3aed', shape: 'round-rectangle' },
    asset: { color: '#7c3aed', shape: 'rectangle' },
    device: { color: '#475569', shape: 'rectangle' },
    user: { color: '#16a34a', shape: 'ellipse' },
    vendor: { color: '#ea580c', shape: 'diamond' },
    control: { color: '#0f766e', shape: 'hexagon' },
    implementation: { color: '#0d9488', shape: 'hexagon' },
    risk: { color: '#b91c1c', shape: 'octagon' },
    framework: { color: '#6b7280', shape: 'tag' },
    classification: { color: '#6b7280', shape: 'tag' },
}

const BAND_COLOR = {
    low: '#16a34a',
    moderate: '#ca8a04',
    elevated: '#ea580c',
    critical: '#dc2626',
    unknown: '#9ca3af',
}

const TYPE_LABEL = {
    data_asset: 'Data asset',
    application: 'Application',
    asset: 'System',
    device: 'Device',
    user: 'Person',
    vendor: 'Vendor',
    control: 'Control',
    implementation: 'Implementation',
    risk: 'Risk',
    framework: 'Framework',
    classification: 'Classification',
}

const isDark = () => document.documentElement.classList.contains('dark')
const textColor = () => (isDark() ? '#e5e7eb' : '#0f172a')
const mutedColor = () => (isDark() ? '#94a3b8' : '#64748b')
const edgeColor = () => (isDark() ? '#64748b' : '#94a3b8')
const labelBackground = () => (isDark() ? '#030712' : '#ffffff')

function readJson(id) {
    const element = document.getElementById(id)

    if (!element) {
        return null
    }

    try {
        return JSON.parse(element.textContent)
    } catch {
        return null
    }
}

const labels = () => readJson('data-map-labels') ?? {
    types: TYPE_LABEL,
    bands: { low: 'Low', moderate: 'Moderate', elevated: 'Elevated', critical: 'Critical', unknown: 'Unknown' },
    unknown: 'Unknown',
    risk: 'Risk',
    volume: ':value records/day',
}

function showSelection(node) {
    const panel = document.getElementById('data-map-selection')

    if (!panel) {
        return
    }

    panel.replaceChildren()

    if (!node) {
        const placeholder = document.createElement('p')
        placeholder.className = 'text-sm text-gray-500 dark:text-gray-400'
        placeholder.textContent = panel.dataset.placeholder ?? ''
        panel.append(placeholder)

        return
    }

    const data = node.data()
    const copy = labels()
    const title = document.createElement('p')
    title.className = 'text-base font-semibold text-gray-950 dark:text-white'
    title.textContent = data.label
    panel.append(title)

    const type = document.createElement('p')
    type.className = 'mt-1 text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400'
    type.textContent = copy.types?.[data.type] ?? TYPE_LABEL[data.type] ?? data.type
    panel.append(type)

    if (data.risk) {
        const risk = document.createElement('p')
        risk.className = 'mt-3 text-sm font-medium text-gray-950 dark:text-white'
        const band = copy.bands?.[data.risk.band] ?? data.risk.band
        risk.textContent = `${copy.risk} ${data.risk.index ?? copy.unknown} · ${band}`
        panel.append(risk)
    }

    if (data.meta && typeof data.meta === 'object') {
        const list = document.createElement('dl')
        list.className = 'mt-3 grid grid-cols-2 gap-x-3 gap-y-1 text-sm'

        Object.entries(data.meta).forEach(([key, value]) => {
            const term = document.createElement('dt')
            term.className = 'text-gray-500 dark:text-gray-400'
            term.textContent = key

            const detail = document.createElement('dd')
            detail.className = 'text-gray-950 dark:text-white'
            detail.textContent = String(value)

            list.append(term, detail)
        })

        panel.append(list)
    }
}

function initGraph() {
    const container = document.getElementById('data-map-graph')
    const graph = readJson('data-map-graph-data')

    if (!container || !graph) {
        return
    }

    if (container._cy) {
        container._cy.destroy()
    }

    const elements = [
        ...graph.nodes.map((node) => ({ data: node })),
        ...graph.edges.map((edge) => ({ data: edge })),
    ]

    const cy = cytoscape({
        container,
        elements,
        wheelSensitivity: 0.2,
        style: [
            {
                selector: 'node',
                style: {
                    'background-color': (node) => TYPE_STYLE[node.data('type')]?.color ?? '#64748b',
                    shape: (node) => TYPE_STYLE[node.data('type')]?.shape ?? 'round-rectangle',
                    label: 'data(label)',
                    color: textColor(),
                    'font-size': 10,
                    'font-weight': 500,
                    'text-wrap': 'wrap',
                    'text-max-width': 130,
                    'text-valign': 'bottom',
                    'text-margin-y': 5,
                    width: 34,
                    height: 34,
                    'border-width': (node) => (node.data('risk') ? 4 : 1),
                    'border-color': (node) => BAND_COLOR[node.data('risk')?.band] ?? (isDark() ? '#334155' : '#cbd5e1'),
                },
            },
            {
                selector: 'node[type = "data_asset"]',
                style: {
                    width: 54,
                    height: 54,
                },
            },
            {
                selector: 'edge',
                style: {
                    width: (edge) => {
                        const records = edge.data('records')

                        return records ? Math.min(6, 1 + Math.log10(records + 1)) : 1.5
                    },
                    'line-color': (edge) => (edge.data('encrypted') === false ? '#dc2626' : (edge.data('encrypted') === true ? '#2563eb' : edgeColor())),
                    'target-arrow-color': (edge) => (edge.data('encrypted') === false ? '#dc2626' : (edge.data('encrypted') === true ? '#2563eb' : edgeColor())),
                    'target-arrow-shape': 'triangle',
                    'curve-style': 'bezier',
                    label: 'data(label)',
                    'font-size': 7,
                    color: mutedColor(),
                    'text-rotation': 'autorotate',
                    'text-background-color': labelBackground(),
                    'text-background-opacity': 0.8,
                    'text-background-padding': 1,
                },
            },
            {
                selector: 'edge[provenance = "demo"]',
                style: {
                    'line-style': 'dashed',
                },
            },
            {
                selector: '.highlighted',
                style: {
                    'border-color': '#0f172a',
                    'border-width': 3,
                },
            },
            {
                selector: '.dimmed',
                style: {
                    opacity: 0.25,
                },
            },
        ],
        layout: {
            name: 'fcose',
            animate: false,
            randomize: false,
            fit: true,
            padding: 30,
            nodeRepulsion: 6000,
            idealEdgeLength: 90,
        },
    })

    cy.on('tap', 'node', (event) => {
        const node = event.target
        cy.elements().removeClass('highlighted dimmed')
        node.addClass('highlighted')
        node.neighborhood().addClass('highlighted')
        cy.elements().not(node.closedNeighborhood()).addClass('dimmed')
        showSelection(node)
    })

    cy.on('tap', (event) => {
        if (event.target === cy) {
            cy.elements().removeClass('highlighted dimmed')
            showSelection(null)
        }
    })

    container._cy = cy
    showSelection(null)
}

function initSankey() {
    const container = document.getElementById('data-map-sankey')
    const flows = readJson('data-map-sankey-data')

    if (!container || !flows) {
        return
    }

    if (container._chart) {
        container._chart.dispose()
    }

    const chart = echarts.init(container, null, { renderer: 'canvas' })
    chart.setOption({
        tooltip: {
            trigger: 'item',
            formatter: (params) => {
                if (params.dataType === 'edge') {
                    const volume = labels().volume.replace(':value', params.data.value.toLocaleString())

                    return `${params.data.source} → ${params.data.target}<br/>${volume}`
                }

                return params.name
            },
        },
        series: [
            {
                type: 'sankey',
                data: flows.nodes,
                links: flows.links,
                emphasis: { focus: 'adjacency' },
                lineStyle: {
                    color: 'gradient',
                    curveness: 0.5,
                    opacity: 0.45,
                },
                label: {
                    color: textColor(),
                    fontSize: 11,
                },
            },
        ],
    })

    container._chart = chart

    if (container._resize) {
        window.removeEventListener('resize', container._resize)
    }

    container._resize = () => chart.resize()
    window.addEventListener('resize', container._resize, { passive: true })
}

function initAll() {
    initGraph()
    initSankey()
}

window.OpenGRCDataMap = { initAll }

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initAll)
} else {
    initAll()
}

document.addEventListener('livewire:navigated', initAll)

new MutationObserver(() => {
    if (document.getElementById('data-map-graph') || document.getElementById('data-map-sankey')) {
        initAll()
    }
}).observe(document.documentElement, { attributes: true, attributeFilter: ['class'] })

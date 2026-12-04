/*
 * Spaces Reports (1.0.0, moved from Desk Reservations 1.15.0, unchanged):
 * draws each .es_sp_chart placeholder with Apache ECharts, which core loads
 * on demand (es_load('echarts')), so no other page downloads it. Registered
 * for every page of the module; on a page with no placeholder it does
 * nothing.
 *
 * The numbers come in the placeholder's data-chart (built in PHP,
 * Concerns\ReportScreens::office_charts() / person_charts()): a bar chart,
 * stacked when it has more than one series, horizontal when asked. The same
 * numbers are in the "Show as a table" beneath it, so nothing here is the
 * only way to read them. Loader and base options copied from Bluesheets'
 * reports.js.
 */
(function () {
    'use strict';

    var INK = '#12313B', MUTED = '#4A626A', LINE = '#D5E3E7', GRID = '#EEF3F5';

    var base = {
        textStyle: {fontFamily: 'Open Sans, Helvetica, Arial, sans-serif', color: INK},
        aria: {enabled: true},
        animationDuration: 400
    };

    var axis = {
        axisLine: {lineStyle: {color: LINE}},
        axisTick: {show: false},
        axisLabel: {color: MUTED, fontSize: 11},
        splitLine: {lineStyle: {color: GRID}}
    };

    function bar(d) {
        var suffix = d.suffix || '';
        var stacked = !!d.stacked;
        var horizontal = !!d.horizontal;
        var format = function (v) { return (Number(v) || 0) + suffix; };

        var category = Object.assign({}, axis, {type: 'category', data: d.labels});
        var value = Object.assign({}, axis, {type: 'value',
            axisLabel: {color: MUTED, fontSize: 11, formatter: function (v) { return v + suffix; }}});
        if (horizontal) {
            category.inverse = true;
            //every desk or room named, not every other one (ECharts thins crowded labels)
            category.axisLabel = {color: INK, fontSize: 12, interval: 0};
        }

        return {
            grid: {left: 8, right: horizontal ? 40 : 12, top: stacked ? 32 : 16, bottom: 4, containLabel: true},
            legend: stacked ? {top: 0, right: 0, itemWidth: 12, itemHeight: 8, textStyle: {color: MUTED, fontSize: 12}} : undefined,
            tooltip: {trigger: 'axis', axisPointer: {type: 'shadow'}, valueFormatter: format},
            xAxis: horizontal ? value : category,
            yAxis: horizontal ? category : value,
            series: (d.series || []).map(function (s, i) {
                var last = i === d.series.length - 1;
                return {
                    name: s.name, type: 'bar', data: s.values, barMaxWidth: horizontal ? 16 : 28,
                    stack: stacked ? 'total' : undefined,
                    itemStyle: {color: s.color, borderRadius: !stacked || last ? (horizontal ? [0, 3, 3, 0] : [3, 3, 0, 0]) : 0},
                    label: {show: true, position: stacked ? 'inside' : (horizontal ? 'right' : 'top'),
                            color: stacked ? '#fff' : MUTED, fontSize: 11,
                            formatter: function (p) { return stacked && !Number(p.value) ? '' : format(p.value); }}
                };
            })
        };
    }

    function draw(el) {
        if (el.getAttribute('data-drawn')) { return; }
        var data;
        try { data = JSON.parse(el.dataset.chart || 'null'); } catch (e) { data = null; }
        if (!data || data.type !== 'bar') { return; }

        el.setAttribute('data-drawn', '1');
        var chart = window.echarts.init(el, null, {renderer: 'svg'});
        chart.setOption(Object.assign({}, base, bar(data)));
        window.addEventListener('resize', function () { chart.resize(); });
    }

    //the charts never drew; the tables are still there, so open them so the numbers show
    function openTables() {
        document.querySelectorAll('.es_sp_rep_table').forEach(function (d) { d.open = true; });
    }

    function start() {
        var charts = document.querySelectorAll('.es_sp_chart');
        if (!charts.length) { return; }

        if (typeof window.es_load !== 'function') {
            openTables();
            return;
        }

        window.es_load('echarts').then(function () {
            charts.forEach(draw);
        }).catch(openTables);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

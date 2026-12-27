/**
 * EcoTrack — Chart Helpers
 * File: assets/js/charts.js
 *
 * Usage: list 'charts.js' in $pageScripts on pages that need charts. PHP
 * hands the data over in JSON blocks, which are data, not code, so they
 * work under the Content Security Policy:
 *
 *   <script type="application/json" id="categoryData"><?= jsonForHtml(getCategoryBreakdown($uid)) ?></script>
 *   <script type="application/json" id="co2Data"><?= jsonForHtml(getCO2Savings($uid)) ?></script>
 *
 * The goal progress bar reads its percentage from data-percent.
 */

'use strict';

/* ═══════════════════════════════════════════════════════════
 *  CATEGORY BREAKDOWN DONUT CHART
 *  Canvas element: <canvas id="categoryChart"></canvas>
 * ═══════════════════════════════════════════════════════════ */
function initCategoryChart(data) {
  const canvas = document.getElementById('categoryChart');
  if (!canvas || typeof Chart === 'undefined') return;

  // Show "No data yet" message if all zeros
  const total = data.data.reduce((a, b) => a + b, 0);
  if (total === 0) {
    const parent = canvas.parentElement;
    canvas.style.display = 'none';
    const msg = document.createElement('p');
    msg.className   = 'chart-empty';
    msg.textContent = 'Log your first activity to see your category breakdown!';
    parent.appendChild(msg);
    return;
  }

  new Chart(canvas, {
    type: 'doughnut',
    data: {
      labels  : data.labels,
      datasets: [{
        data           : data.data,
        backgroundColor: data.colors,
        borderWidth    : 2,
        borderColor    : '#ffffff',
        hoverOffset    : 8,
      }],
    },
    options: {
      responsive         : true,
      maintainAspectRatio: true,
      cutout             : '62%',
      plugins: {
        legend: {
          position: 'bottom',
          labels  : {
            padding    : 16,
            font       : { size: 13, family: "'Segoe UI', sans-serif" },
            usePointStyle: true,
          },
        },
        tooltip: {
          callbacks: {
            label: (ctx) => {
              const pct = ((ctx.parsed / total) * 100).toFixed(1);
              return ` ${ctx.label}: ${ctx.parsed} pts (${pct}%)`;
            },
          },
        },
      },
      animation: {
        animateRotate : true,
        animateScale  : true,
        duration      : 800,
        easing        : 'easeInOutQuart',
      },
    },
  });
}

/* ═══════════════════════════════════════════════════════════
 *  CO2 SAVINGS LINE CHART
 *  Canvas element: <canvas id="co2Chart"></canvas>
 * ═══════════════════════════════════════════════════════════ */
function initCO2Chart(data) {
  const canvas = document.getElementById('co2Chart');
  if (!canvas || typeof Chart === 'undefined') return;

  // Dates sit at their true distance apart. As plain labels they were evenly
  // spaced, which drew a two-week gap the same width as a single day.
  const DAY = 24 * 60 * 60 * 1000;
  const points = data.labels.map((label, i) => ({ x: Date.parse(label), y: data.data[i] }));
  const first = points[0].x;
  const last = points[points.length - 1].x;
  const formatDay = (ms) => new Date(ms).toLocaleDateString('en-GB', {
    day: 'numeric', month: 'short', timeZone: 'UTC',
  });
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  new Chart(canvas, {
    type: 'line',
    data: {
      datasets: [{
        data            : points,
        borderColor     : '#2d936c',
        backgroundColor : 'rgba(45,147,108,0.12)',
        borderWidth     : 2,
        // A single day has no line to draw, so show it as a dot.
        pointRadius     : points.length === 1 ? 4 : 0,
        pointHoverRadius: 5,
        pointBackgroundColor: '#2d936c',
        fill            : true,
      }],
    },
    options: {
      responsive         : true,
      maintainAspectRatio: false,
      interaction        : { mode: 'nearest', axis: 'x', intersect: false },
      plugins: {
        legend : { display: false },
        tooltip: {
          displayColors: false,
          callbacks: {
            title: (items) => formatDay(items[0].parsed.x),
            label: (ctx) => `${ctx.parsed.y.toFixed(2)} kg CO₂ saved so far`,
          },
        },
      },
      scales: {
        x: {
          type : 'linear',
          min  : first === last ? first - DAY : first,
          max  : first === last ? last + DAY : last,
          grid : { display: false },
          ticks: { maxRotation: 0, callback: formatDay },
          // Whole days on an even step, counted back so the latest day is
          // always labelled.
          afterBuildTicks: (axis) => {
            const step = Math.max(1, Math.ceil((axis.max - axis.min) / DAY / 5)) * DAY;
            axis.ticks = [];
            for (let ms = axis.max; ms >= axis.min; ms -= step) axis.ticks.unshift({ value: ms });
          },
        },
        y: {
          beginAtZero: true,
          border: { display: false },
          ticks : { maxTicksLimit: 5, callback: (v) => `${Number(v.toFixed(2))} kg` },
          grid  : { color: '#e8efeb' },
        },
      },
      animation: reduceMotion ? false : { duration: 600 },
    },
  });
}

/* ═══════════════════════════════════════════════════════════
 *  POINTS GOAL PROGRESS BAR  (not a Chart.js chart — pure CSS)
 *  Updates the inline progress bar on the dashboard.
 * ═══════════════════════════════════════════════════════════ */
function initGoalProgressBar(percent) {
  const bar = document.getElementById('goalProgressBar');
  if (!bar) return;

  percent = Math.min(100, Math.max(0, percent));
  bar.style.width = percent + '%';

  const track = bar.closest('.progress-bar');
  if (track) track.setAttribute('aria-valuenow', percent);

  // Colour-coded: red < 33%, amber < 66%, green >= 66%
  bar.className = 'progress-fill';
  if (percent >= 66)      bar.classList.add('progress-fill--green');
  else if (percent >= 33) bar.classList.add('progress-fill--amber');
  else                    bar.classList.add('progress-fill--red');

  // The label is rendered server-side with the full "45 / 100 points - 45%
  // complete" text. Overwriting it here would throw that detail away.
}

/* ═══════════════════════════════════════════════════════════
 *  AUTO-INIT on DOMContentLoaded
 * ═══════════════════════════════════════════════════════════ */
/**
 * If Chart.js failed to load, say so in place of the canvas instead of
 * leaving a silent blank box.
 */
function reportMissingChartLibrary() {
  document.querySelectorAll('#categoryChart, #co2Chart').forEach(canvas => {
    const msg = document.createElement('p');
    msg.className = 'chart-empty';
    msg.textContent = 'Charts could not be loaded. Refresh the page to try again.';
    canvas.parentElement.replaceChild(msg, canvas);
  });
}

document.addEventListener('DOMContentLoaded', () => {
  const categoryData = readPageData('categoryData');
  const co2Data = readPageData('co2Data');
  const wantsChart = categoryData !== null || co2Data !== null;

  if (wantsChart && typeof Chart === 'undefined') {
    reportMissingChartLibrary();
  } else {
    if (categoryData) initCategoryChart(categoryData);
    if (co2Data) initCO2Chart(co2Data);
  }

  // The progress bar is pure CSS and does not need Chart.js.
  const goalBar = document.getElementById('goalProgressBar');
  if (goalBar && goalBar.dataset.percent !== undefined) {
    initGoalProgressBar(parseInt(goalBar.dataset.percent, 10) || 0);
  }
});

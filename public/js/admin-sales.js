(() => {
    const chart = document.querySelector('[data-sales-chart]');
    if (!chart) return;

    const canvas = chart.querySelector('canvas');
    const context = canvas.getContext('2d');
    if (!context) return;

    const points = JSON.parse(chart.dataset.salesChart);
    const tooltip = chart.querySelector('output');
    const labels = new Intl.NumberFormat('en-TZ', { notation: 'compact', maximumFractionDigits: 1 });
    const money = new Intl.NumberFormat('en-TZ', { style: 'currency', currency: 'TZS', currencyDisplay: 'code' });

    let highlighted = null;
    let positions = [];

    function draw() {
        const width = chart.clientWidth;
        const height = chart.clientHeight;
        const pixelRatio = window.devicePixelRatio || 1;
        canvas.width = width * pixelRatio;
        canvas.height = height * pixelRatio;
        context.setTransform(pixelRatio, 0, 0, pixelRatio, 0, 0);

        const left = 42;
        const right = width - 18;
        const top = 14;
        const bottom = height - 29;
        const plotWidth = Math.max(0, right - left);
        const max = Math.max(1, ...points.map(({ cents }) => cents / 100));
        const order = 10 ** Math.floor(Math.log10(max));
        const ceiling = Math.ceil(max / order) * order;

        const colors = getComputedStyle(chart);
        const color = (name) => colors.getPropertyValue('--sales-chart-' + name).trim();
        context.font = '11px system-ui, sans-serif';
        context.fillStyle = color('label');
        context.strokeStyle = color('grid');
        context.textAlign = 'right';
        context.textBaseline = 'middle';

        for (let index = 0; index <= 4; index++) {
            const y = bottom - (bottom - top) * index / 4;
            context.beginPath();
            context.moveTo(left, y);
            context.lineTo(right, y);
            context.stroke();
            context.fillText(labels.format(ceiling * index / 4), left - 8, y);
        }

        positions = points.map(({ cents }, index) => ({
            x: points.length === 1 ? left + plotWidth / 2 : left + plotWidth * index / (points.length - 1),
            y: bottom - (bottom - top) * (cents / 100) / ceiling,
        }));
        const last = positions.length - 1;
        const labelCount = Math.min(last, width < 400 ? 3 : 6);

        context.textBaseline = 'top';
        for (let index = 0; index <= labelCount; index++) {
            const point = labelCount === 0 ? 0 : Math.round(last * index / labelCount);
            context.textAlign = labelCount === 0 ? 'center' : index === labelCount ? 'right' : index === 0 ? 'left' : 'center';
            context.fillText(points[point].date, positions[point].x, bottom + 10);
        }

        if (points.every(({ cents }) => cents === 0)) return;

        const line = new Path2D();
        line.moveTo(positions[0].x, positions[0].y);
        if (positions.length === 1) {
            context.fillStyle = color('line');
            context.beginPath();
            context.arc(positions[0].x, positions[0].y, 4.5, 0, 2 * Math.PI);
            context.fill();
            return;
        }
        positions.slice(1).forEach(({ x, y }) => line.lineTo(x, y));
        const area = new Path2D(line);
        area.lineTo(right, bottom);
        area.lineTo(left, bottom);
        area.closePath();

        const fill = context.createLinearGradient(0, top, 0, bottom);
        fill.addColorStop(0, color('fill-top'));
        fill.addColorStop(1, color('fill-bottom'));
        context.fillStyle = fill;
        context.fill(area);
        context.strokeStyle = color('line');
        context.lineWidth = 2.5;
        context.lineJoin = 'round';
        context.stroke(line);

        if (highlighted !== null) {
            const { x, y } = positions[highlighted];
            context.fillStyle = color('line');
            context.beginPath();
            context.arc(x, y, 4.5, 0, 2 * Math.PI);
            context.fill();
        }
    }

    canvas.addEventListener('pointermove', (event) => {
        if (!positions.length || points.every(({ cents }) => cents === 0)) return;
        const offset = event.clientX - canvas.getBoundingClientRect().left;
        const first = positions[0].x;
        const last = positions[positions.length - 1].x;
        highlighted = Math.max(0, Math.min(positions.length - 1,
            last === first ? 0 : Math.round((offset - first) * (positions.length - 1) / (last - first))));
        draw();

        const point = points[highlighted];
        tooltip.textContent = `${point.date} · ${money.format(point.cents / 100)}`;
        tooltip.hidden = false;
        const left = Math.min(chart.clientWidth - tooltip.offsetWidth - 8,
            Math.max(8, positions[highlighted].x - tooltip.offsetWidth / 2));
        tooltip.style.left = `${left}px`;
        tooltip.style.top = `${Math.max(0, positions[highlighted].y - 42)}px`;
    });

    canvas.addEventListener('pointerleave', () => {
        highlighted = null;
        tooltip.hidden = true;
        draw();
    });

    document.addEventListener('admin-theme-change', draw);
    new ResizeObserver(draw).observe(chart);
})();

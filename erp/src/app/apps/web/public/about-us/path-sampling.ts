/**
 * @file path-sampling.ts
 * @path src/app/apps/web/public/about-us/path-sampling.ts
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Lines of the About page scroll scenes built and sampled in plain numbers: the SVG
 *   path data together with points along it and the length up to each point. The frames then
 *   only look numbers up (binary search) and never ask the SVG for its geometry (60fps rule).
 * @dependencies none
 */

/** A point of a line. */
export interface Point {
  x: number;
  y: number;
}

/**
 * @description A line ready for drawing: its path data and samples.
 * @param d Path data for the SVG.
 * @param xs / ys Points along the line, in order.
 * @param lens Length of the line up to each point (lens[0] = 0).
 * @param length Total length.
 */
export interface SampledLine {
  d: string;
  xs: number[];
  ys: number[];
  lens: number[];
  length: number;
}

/** Points per curve (enough for a smooth tip and a precise length). */
const SAMPLES = 16;

/** Collects samples while the path is built. */
class Builder {
  d = '';
  readonly xs: number[] = [];
  readonly ys: number[] = [];
  readonly lens: number[] = [];

  start(p: Point): void {
    this.d = `M${p.x.toFixed(1)} ${p.y.toFixed(1)}`;
    this.add(p.x, p.y);
  }

  line(p: Point): void {
    this.d += ` L${p.x.toFixed(1)} ${p.y.toFixed(1)}`;
    this.add(p.x, p.y);
  }

  /** Quadratic curve (rounded corner) through the control point c. */
  quad(c: Point, p: Point): void {
    const a = { x: this.xs[this.xs.length - 1], y: this.ys[this.ys.length - 1] };
    this.d += ` Q${c.x.toFixed(1)} ${c.y.toFixed(1)} ${p.x.toFixed(1)} ${p.y.toFixed(1)}`;
    for (let k = 1; k <= SAMPLES; k++) {
      const t = k / SAMPLES;
      const u = 1 - t;
      this.add(u * u * a.x + 2 * u * t * c.x + t * t * p.x, u * u * a.y + 2 * u * t * c.y + t * t * p.y);
    }
  }

  /** Cubic curve with the control points c1 and c2. */
  cubic(c1: Point, c2: Point, p: Point): void {
    const a = { x: this.xs[this.xs.length - 1], y: this.ys[this.ys.length - 1] };
    this.d += ` C${c1.x.toFixed(1)} ${c1.y.toFixed(1)} ${c2.x.toFixed(1)} ${c2.y.toFixed(1)} ${p.x.toFixed(1)} ${p.y.toFixed(1)}`;
    for (let k = 1; k <= SAMPLES * 2; k++) {
      const t = k / (SAMPLES * 2);
      const u = 1 - t;
      const w = [u * u * u, 3 * u * u * t, 3 * u * t * t, t * t * t];
      this.add(w[0] * a.x + w[1] * c1.x + w[2] * c2.x + w[3] * p.x, w[0] * a.y + w[1] * c1.y + w[2] * c2.y + w[3] * p.y);
    }
  }

  done(): SampledLine {
    return { d: this.d, xs: this.xs, ys: this.ys, lens: this.lens, length: this.lens[this.lens.length - 1] ?? 0 };
  }

  private add(x: number, y: number): void {
    const last = this.xs.length - 1;
    this.lens.push(last < 0 ? 0 : this.lens[last] + Math.hypot(x - this.xs[last], y - this.ys[last]));
    this.xs.push(x);
    this.ys.push(y);
  }
}

/**
 * @description A line through the points with straight segments and rounded corners.
 * @param points At least two points (repeated points are skipped).
 * @param radius Corner radius in px (smaller where a segment is short).
 * @returns The sampled line (empty path for fewer than two points).
 */
export function roundedPolyline(points: Point[], radius: number): SampledLine {
  const pts = points.filter((p, i) => i === 0 || Math.hypot(p.x - points[i - 1].x, p.y - points[i - 1].y) > 0.5);
  const b = new Builder();
  if (pts.length < 2) return { d: '', xs: [], ys: [], lens: [], length: 0 };
  b.start(pts[0]);
  for (let i = 1; i < pts.length - 1; i++) {
    const prev = pts[i - 1];
    const cur = pts[i];
    const next = pts[i + 1];
    const inLen = Math.hypot(cur.x - prev.x, cur.y - prev.y);
    const outLen = Math.hypot(next.x - cur.x, next.y - cur.y);
    const r = Math.min(radius, inLen / 2, outLen / 2);
    const from = { x: cur.x - ((cur.x - prev.x) / inLen) * r, y: cur.y - ((cur.y - prev.y) / inLen) * r };
    const to = { x: cur.x + ((next.x - cur.x) / outLen) * r, y: cur.y + ((next.y - cur.y) / outLen) * r };
    b.line(from);
    b.quad(cur, to);
  }
  b.line(pts[pts.length - 1]);
  return b.done();
}

/**
 * @description A smooth line from the start through the points, each step a cubic curve with
 *   flat tangents (x grows along the line: the growth curve of the milestones).
 * @param start Start of the line (left edge).
 * @param points The points it passes, from left to right.
 * @returns The sampled line.
 */
export function smoothThrough(start: Point, points: Point[]): SampledLine {
  const b = new Builder();
  b.start(start);
  let a = start;
  for (const p of points) {
    const mx = (a.x + p.x) / 2;
    b.cubic({ x: mx, y: a.y }, { x: mx, y: p.y }, p);
    a = p;
  }
  return b.done();
}

/**
 * @description Index of the first sample whose value reaches the target, interpolated with the
 *   previous one (values grow along the line).
 * @param values Growing values (lens, or xs of a line going right).
 * @param target Value looked for.
 * @returns [previous sample, the sample reached, share 0–1 between them].
 */
export function locate(values: number[], target: number): [number, number, number] {
  let lo = 0;
  let hi = values.length - 1;
  while (lo < hi) {
    const mid = (lo + hi) >> 1;
    if (values[mid] < target) lo = mid + 1; else hi = mid;
  }
  const prev = Math.max(0, lo - 1);
  const span = values[lo] - values[prev];
  return [prev, lo, span > 0 ? Math.min(1, Math.max(0, (target - values[prev]) / span)) : 1];
}

/**
 * @description Point of the line at the given drawn length.
 * @param line Sampled line.
 * @param drawn Length from the start (clamped to the line).
 * @returns The point.
 */
export function pointAt(line: SampledLine, drawn: number): Point {
  if (!line.xs.length) return { x: 0, y: 0 };
  const [a, b, k] = locate(line.lens, Math.max(0, Math.min(line.length, drawn)));
  return { x: line.xs[a] + (line.xs[b] - line.xs[a]) * k, y: line.ys[a] + (line.ys[b] - line.ys[a]) * k };
}

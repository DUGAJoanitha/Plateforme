import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  BarElement,
  LineElement,
  PointElement,
  ArcElement,
  Tooltip,
  Legend,
  Filler,
} from 'chart.js'

// Single registration point for every chart widget (Gauge/Line/Bar/Combo) —
// client-only because Chart.js needs a canvas, which doesn't exist during SSR.
export default defineNuxtPlugin(() => {
  ChartJS.register(CategoryScale, LinearScale, BarElement, LineElement, PointElement, ArcElement, Tooltip, Legend, Filler)
})

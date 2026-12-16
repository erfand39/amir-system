const paths = {
  pulse: '<path d="M2 10v4m4-8v12m4-15v18m4-13v8m4-11v14m4-9v4"/>',
  grid: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
  car: '<path d="M3 16V11l3-6h12l3 6v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1zm0-5h18M5 17v2m14-2v2M6 14h2m8 0h2"/>',
  tag: '<path d="M3 3h9l10 10-9 9L3 12Z"/><circle cx="8" cy="8" r="1.4"/>',
  book: '<path d="M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14"/>',
  clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l4 2"/>',
  radio: '<rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="7" cy="12" r="2.5"/><path d="M12 10h7m-7 4h2m3 0h2"/>',
  woofer: '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="3"/>',
  cable: '<path d="M6 3v4m-2 0h4v5H4zM18 21v-4m-2 0h4v-5h-4zM6 12v4a3 3 0 0 0 6 0V8a3 3 0 0 1 6 0v4"/>',
  layers: '<path d="m2 7 10-5 10 5-10 5zM2 12l10 5 10-5M2 17l10 5 10-5"/>',
  speaker:
    '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><circle cx="12" cy="12" r="1"/>',
  search: '<circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/>',
  cart: '<path d="M3 3h2l3 12h10l3-8H6M9 20h.01M18 20h.01"/>',
  user: '<circle cx="12" cy="8" r="4"/><path d="M4 21v-2a7 7 0 0 1 14 0v2"/>',
  arrow: '<path d="M20 12H4m6-6-6 6 6 6"/>',
  check: '<path d="m5 12 4 4L20 5"/>',
  shield:
    '<path d="m12 3 8 3v6c0 5-8 9-8 9s-8-4-8-9V6z"/><path d="m8 12 3 3 5-6"/>',
  truck:
    '<path d="M2 5h12v12H2zM14 9h4l4 4v4h-8"/><circle cx="6" cy="18" r="2"/><circle cx="18" cy="18" r="2"/>',
  tool: '<path d="m14 6 4-4a7 7 0 0 1-8 9L3 18a2 2 0 0 0 3 3l7-8a7 7 0 0 1 9-8l-4 4-4-3z"/>',
  headphone: '<path d="M3 15v-4a9 9 0 0 1 18 0v4M3 13h4v8H3zM17 13h4v8h-4z"/>',
  compare: '<path d="M8 3v18M16 3v18M3 7l5-4 5 4M11 17l5 4 5-4"/>',
  moon: '<path d="M21 13A9 9 0 0 1 11 3a9 9 0 1 0 10 10z"/>',
  heart: '<path d="m12 21-8-8a5 5 0 0 1 8-6 5 5 0 0 1 8 6z"/>',
  box: '<path d="m3 7 9-5 9 5v11l-9 5-9-5zM3 7l9 5 9-5M12 12v11"/>',
  home: '<path d="m2 11 10-9 10 9M5 9v13h14V9M10 22v-8h4v8"/>',
  close: '<path d="m5 5 14 14M19 5 5 19"/>',
  trash: '<path d="M3 6h18M9 6V3h6v3M6 6l1 15h10l1-15M10 10v7M14 10v7"/>',
  sliders: '<path d="M4 6h16M4 18h16M8 3v6M16 15v6M4 12h16M12 9v6"/>',
  lock: '<rect x="4" y="10" width="16" height="12" rx="2"/><path d="M7 10V6a5 5 0 0 1 10 0v4"/>',
  chart: '<path d="M3 3v18h18M7 17v-5M12 17V7M17 17v-9"/>',
  logout: '<path d="M9 3H3v18h6M10 12h12m-5-5 5 5-5 5"/>',
  print: '<path d="M6 8V2h12v6M6 18H3V8h18v10h-3M6 14h12v8H6z"/>',
};
export const icon = (n) =>
  `<svg viewBox="0 0 24 24" aria-hidden="true">${paths[n] || paths.speaker}</svg>`;

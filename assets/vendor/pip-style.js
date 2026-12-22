// Veste e colora Pip. Uso: lottie.loadAnimation({ animationData: pipStyle(json, { color: "rosa", accessories: ["santa_hat", "skates"] }), ... })
// color: "grigio" (originale), "bianco", "nero", "marrone", "crema", "rosa", "azzurro", "menta", "lilla"
// eyes: "arancio", "giallo", "verde", "azzurro", "blu", "viola", "rosa", "rosso", "nocciola" (senza questa opzione resta l'occhio del colore scelto)
// food (solo pip-eat): "panettone", "pandoro", "pane", "pizza", "cornetto", "biscotto", "mais", "semi"
// accessories: santa_hat, crown, flower, headphones, glasses, scarf, bow_tie, tie, pearls, mail_bag, shoes, skates, heels, purse, tote, sunglasses, beanie, baseball_cap
const PIP_EYES = {"arancio": "#EE9C3C", "giallo": "#FFD02E", "verde": "#3FBF6B", "azzurro": "#35A7F0", "blu": "#3B5BDB", "viola": "#9B5DE5", "rosa": "#F0609E", "rosso": "#E03E3E", "nocciola": "#A5663A"};
const PIP_COLORS = {"bianco": {"#7F8AA8": "#F1F2F7", "#8E99B4": "#ECEEF4", "#A3AEC6": "#E6E9F1", "#C7CEDE": "#FFFFFF", "#55607E": "#A5ABBE", "#949EB8": "#F5F6F9", "#535C77": "#858CA5", "#6A7490": "#A5ABBE", "#3E4560": "#B4BBCF", "#828DAA": "#F1F2F7", "#6C7692": "#D1D3DE", "#B0BAD0": "#F1F3F7", "#8E99B5": "#ECEEF4", "#6FC2A2": "#BFE6D6", "#8FA9C8": "#CAD6E3", "#A184D6": "#D6C6F0", "#EE9C3C": "#EE9C3C", "#2A2C3C": "#2A2C3C"}, "nero": {"#7F8AA8": "#3B3E50", "#8E99B4": "#44485C", "#A3AEC6": "#50546A", "#C7CEDE": "#666B82", "#55607E": "#262836", "#949EB8": "#484C5F", "#535C77": "#1D1F2B", "#6A7490": "#262836", "#3E4560": "#232634", "#828DAA": "#3B3E50", "#6C7692": "#323545", "#B0BAD0": "#5A5E75", "#8E99B5": "#46495D", "#6FC2A2": "#3FB08C", "#8FA9C8": "#5E86AE", "#A184D6": "#7E5BD0", "#EE9C3C": "#F2A83B", "#2A2C3C": "#F1EFF8"}, "marrone": {"#7F8AA8": "#94644E", "#8E99B4": "#A5755C", "#A3AEC6": "#B98A6C", "#C7CEDE": "#DDBDA3", "#55607E": "#6D4636", "#949EB8": "#AA7F68", "#535C77": "#5C392C", "#6A7490": "#6D4636", "#3E4560": "#6A4030", "#828DAA": "#94644E", "#6C7692": "#835744", "#B0BAD0": "#C9A185", "#8E99B5": "#A6775D", "#6FC2A2": "#D9B26A", "#8FA9C8": "#C48A72", "#A184D6": "#B0627A", "#EE9C3C": "#F0A63C", "#2A2C3C": "#2A2C3C"}, "crema": {"#7F8AA8": "#D8BC94", "#8E99B4": "#DFC8A5", "#A3AEC6": "#E8D6B9", "#C7CEDE": "#F8EEDD", "#55607E": "#A38664", "#949EB8": "#E2CBAA", "#535C77": "#8C6F4F", "#6A7490": "#A38664", "#3E4560": "#A98760", "#828DAA": "#D8BC94", "#6C7692": "#C1A57F", "#B0BAD0": "#EFE1C9", "#8E99B5": "#E0C9A6", "#6FC2A2": "#BFD9A8", "#8FA9C8": "#D1C1AE", "#A184D6": "#E3A9B4", "#EE9C3C": "#D9772F", "#2A2C3C": "#2A2C3C"}, "rosa": {"#7F8AA8": "#E693AF", "#8E99B4": "#EBA3BB", "#A3AEC6": "#F2B7CA", "#C7CEDE": "#FBDFE7", "#55607E": "#B66886", "#949EB8": "#ECAAC0", "#535C77": "#A25675", "#6A7490": "#B66886", "#3E4560": "#BD6B8B", "#828DAA": "#E693AF", "#6C7692": "#D2819E", "#B0BAD0": "#F6C9D7", "#8E99B5": "#ECA5BC", "#6FC2A2": "#F9D9A8", "#8FA9C8": "#DCB2C4", "#A184D6": "#C08BE0", "#EE9C3C": "#F0A040", "#2A2C3C": "#2A2C3C"}, "azzurro": {"#7F8AA8": "#77ADDA", "#8E99B4": "#8BBAE1", "#A3AEC6": "#A3CBEA", "#C7CEDE": "#D3E9F7", "#55607E": "#4D7CA6", "#949EB8": "#93BFE3", "#535C77": "#3B678F", "#6A7490": "#4D7CA6", "#3E4560": "#4677A3", "#828DAA": "#77ADDA", "#6C7692": "#6598C4", "#B0BAD0": "#B9D8F0", "#8E99B5": "#8DBCE2", "#6FC2A2": "#7FE0C4", "#8FA9C8": "#8EB6D5", "#A184D6": "#9C8BE6", "#EE9C3C": "#F2A23A", "#2A2C3C": "#2A2C3C"}, "menta": {"#7F8AA8": "#7AC0A0", "#8E99B4": "#8ECCAF", "#A3AEC6": "#A7DAC1", "#C7CEDE": "#D6F1E3", "#55607E": "#4D8F74", "#949EB8": "#96CFB4", "#535C77": "#3A7A61", "#6A7490": "#4D8F74", "#3E4560": "#478B72", "#828DAA": "#7AC0A0", "#6C7692": "#67AB8D", "#B0BAD0": "#BCE4D0", "#8E99B5": "#90CDB0", "#6FC2A2": "#F4E08A", "#8FA9C8": "#BAC4B8", "#A184D6": "#7FA8E6", "#EE9C3C": "#F09A3A", "#2A2C3C": "#2A2C3C"}, "lilla": {"#7F8AA8": "#9F89CF", "#8E99B4": "#B09BD9", "#A3AEC6": "#C4B2E5", "#C7CEDE": "#E3D9F5", "#55607E": "#6F5AA3", "#949EB8": "#B3A1DA", "#535C77": "#5B4690", "#6A7490": "#6F5AA3", "#3E4560": "#6B55A2", "#828DAA": "#9F89CF", "#6C7692": "#8B75BC", "#B0BAD0": "#D2C4EC", "#8E99B5": "#B29EDA", "#6FC2A2": "#8FD8D0", "#8FA9C8": "#BEBACC", "#A184D6": "#EE9CC8", "#EE9C3C": "#F2A544", "#2A2C3C": "#2A2C3C"}};
function pipStyle(json, { color = "grigio", eyes, food, accessories } = {}) {
  const d = JSON.parse(JSON.stringify(json)), map = {};
  const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
  const key = (c) => c.slice(0, 3).map((x) => Math.round(x * 255)).join();
  for (const [a, b] of Object.entries(PIP_COLORS[color] || {})) map[rgb(a).join()] = rgb(b).map((x) => x / 255);
  if (PIP_EYES[eyes]) map[rgb("#EE9C3C").join()] = rgb(PIP_EYES[eyes]).map((x) => x / 255);
  const paint = (o) => {
    if (!o || typeof o !== "object") return;
    if ((o.ty === "fl" || o.ty === "st") && !o.c.a) { const q = map[key(o.c.k)]; if (q) o.c.k = [...q, 1]; }
    if (o.ty === "gf") { const k = o.g.k.k; for (let i = 0; i < o.g.p; i++) { const q = map[key(k.slice(4 * i + 1, 4 * i + 4))]; if (q) k.splice(4 * i + 1, 3, ...q); } }
    Object.values(o).forEach(paint);
  };
  d.layers.forEach((l) => {
    if (food && l.nm.startsWith("food_")) l.hd = l.nm !== "food_" + food;
    if (l.nm.startsWith("acc_")) { if (accessories) l.hd = !accessories.includes(l.nm.slice(4)); }
    else if (!/^(food_|cloud|heart|note|z|tears|book|ice)/.test(l.nm)) paint(l.shapes);
  });
  // with footwear on, the toes stay inside the shoe
const shod = d.layers.some((l) => /^acc_(shoes|skates|heels)$/.test(l.nm) && !l.hd);
  d.layers.forEach((l) => { if (l.nm === "toes") l.hd = shod; });
  // layers that stay hidden are dropped, so the player has less to do
  d.layers = d.layers.filter((l) => !(/^(acc_|food_|toes)/.test(l.nm) && l.hd));
  return d;
}
if (typeof module !== "undefined") module.exports = { pipStyle, PIP_COLORS, PIP_EYES };

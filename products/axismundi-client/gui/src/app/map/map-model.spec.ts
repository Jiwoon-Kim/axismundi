import assert from "node:assert/strict";
import test from "node:test";
import { layerChanges, layerFeatures, pointBounds, type MapLayer } from "./map-model.ts";

const layer: MapLayer = {id: "stations", points: [
  {id: "a", latitude: 35.18, longitude: 129.08, label: "A"},
  {id: "b", latitude: 37.57, longitude: 126.98, label: "B", approximate: true},
  {id: "bad", latitude: 91, longitude: 0, label: "out of range"},
]};

test("points become GeoJSON in [longitude, latitude] order, out-of-range points are left out", () => {
  const collection = layerFeatures(layer, "b");
  assert.deepEqual(collection.features.map(f => f.geometry.coordinates), [[129.08, 35.18], [126.98, 37.57]]);
  assert.deepEqual(collection.features.map(f => [f.properties.selected, f.properties.approximate]), [[false, false], [true, true]]);
});

test("bounds cover every point, and an empty map has none", () => {
  assert.deepEqual(pointBounds([{id: "x", points: layer.points.slice(0, 2)}]), [[126.98, 35.18], [129.08, 37.57]]);
  assert.equal(pointBounds([{id: "x", points: []}]), null);
});

test("layers passed after the map loaded are added, and layers no longer passed are removed", () => {
  const other: MapLayer = {id: "ogc", points: []};
  assert.deepEqual(layerChanges(new Set(), [layer]), {add: [layer], remove: []});
  assert.deepEqual(layerChanges(new Set(["stations"]), [layer, other]), {add: [other], remove: []});
  assert.deepEqual(layerChanges(new Set(["stations", "ogc"]), [layer]), {add: [], remove: ["ogc"]});
  assert.deepEqual(layerChanges(new Set(["stations"]), []), {add: [], remove: ["stations"]});
});

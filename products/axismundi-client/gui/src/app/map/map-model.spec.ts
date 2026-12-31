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

test("bounds of points either side of the antimeridian span the short way across it", () => {
  const point = (id: string, longitude: number) => ({id, latitude: 10, longitude, label: id});
  assert.deepEqual(pointBounds([{id: "x", points: [point("e", 179.9), point("w", -179.9)]}]), [[179.9, 10], [-179.9 + 360, 10]]);
  assert.deepEqual(pointBounds([{id: "x", points: [point("a", 170), point("b", -170), point("c", 175)]}]), [[170, 10], [190, 10]]);
  // A single point and a span that does not cross keep their plain bounds.
  assert.deepEqual(pointBounds([{id: "x", points: [point("a", 129)]}]), [[129, 10], [129, 10]]);
  assert.deepEqual(pointBounds([{id: "x", points: [point("a", -10), point("b", 20)]}]), [[-10, 10], [20, 10]]);
});

test("layers passed after the map loaded are added, and layers no longer passed are removed", () => {
  const other: MapLayer = {id: "ogc", points: []};
  assert.deepEqual(layerChanges(new Set(), [layer]), {add: [layer], remove: []});
  assert.deepEqual(layerChanges(new Set(["stations"]), [layer, other]), {add: [other], remove: []});
  assert.deepEqual(layerChanges(new Set(["stations", "ogc"]), [layer]), {add: [], remove: ["ogc"]});
  assert.deepEqual(layerChanges(new Set(["stations"]), []), {add: [], remove: ["stations"]});
});

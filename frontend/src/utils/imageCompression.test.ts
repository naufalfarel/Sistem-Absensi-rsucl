import assert from "node:assert/strict";
import test from "node:test";

import {
  MAX_PROFILE_IMAGE_BYTES,
  calculateTargetDimensions,
  estimateDataUrlDecodedBytes,
  formatBytesLabel,
  isSupportedImageFile,
} from "./imageCompression.ts";

test("isSupportedImageFile mengizinkan gambar raster umum dan menolak SVG/non-gambar", () => {
  assert.equal(isSupportedImageFile({ type: "image/jpeg", name: "foto.jpg" }), true);
  assert.equal(isSupportedImageFile({ type: "image/png", name: "foto.png" }), true);
  assert.equal(isSupportedImageFile({ type: "image/webp", name: "foto.webp" }), true);
  assert.equal(isSupportedImageFile({ type: "", name: "kamera_hp.JPEG" }), true);
  assert.equal(isSupportedImageFile({ type: "image/svg+xml", name: "vector.svg" }), false);
  assert.equal(isSupportedImageFile({ type: "application/pdf", name: "dokumen.pdf" }), false);
});

test("calculateTargetDimensions menskalakan gambar besar tanpa memperbesar gambar kecil", () => {
  assert.deepEqual(calculateTargetDimensions(600, 400, 800), { width: 600, height: 400 });
  assert.deepEqual(calculateTargetDimensions(4000, 3000, 800), { width: 800, height: 600 });
  assert.deepEqual(calculateTargetDimensions(1600, 3200, 800), { width: 400, height: 800 });
});

test("estimateDataUrlDecodedBytes menghitung ukuran biner asli untuk batas 2 MB", () => {
  const sampleOneMb = Buffer.alloc(1024 * 1024, 0x61);
  const dataUrlOneMb = `data:image/jpeg;base64,${sampleOneMb.toString("base64")}`;
  assert.equal(estimateDataUrlDecodedBytes(dataUrlOneMb), 1024 * 1024);

  const sampleOverTwoMb = Buffer.alloc(MAX_PROFILE_IMAGE_BYTES + 128, 0x62);
  const dataUrlOverTwoMb = `data:image/jpeg;base64,${sampleOverTwoMb.toString("base64")}`;
  assert.equal(estimateDataUrlDecodedBytes(dataUrlOverTwoMb) > MAX_PROFILE_IMAGE_BYTES, true);
});

test("formatBytesLabel memformat KB dan MB secara terbaca", () => {
  assert.equal(formatBytesLabel(120 * 1024), "120 KB");
  assert.equal(formatBytesLabel(2 * 1024 * 1024), "2.00 MB");
});

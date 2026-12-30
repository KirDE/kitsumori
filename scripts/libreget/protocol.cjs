'use strict';

const {createHash} = require('node:crypto');

const limit = 1_900_000_000;
const chunk = 256 * 1024;
const videoId = /^[a-zA-Z0-9_-]{11}$/;
const leaseId = /^[a-f0-9]{32}$/;
const tokenPattern = /^[a-zA-Z0-9_-]{43,128}$/;
const digest = () => createHash('sha256');

module.exports = {limit, chunk, videoId, leaseId, tokenPattern, digest};

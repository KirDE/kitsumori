'use strict';

const fs = require('node:fs');

const minute = 60_000;

// Only the dispatcher holding dispatcher.lock writes this bounded history.
// An interrupted lease resumes the same job, with PHP enforcing the attempt limit.
class DispatchWindow {
    constructor(dir) {
        this.path = dir + '/starts.json';
        this.starts = fs.existsSync(this.path) ? JSON.parse(fs.readFileSync(this.path, 'utf8')) : [];
    }

    // A stranded upload still occupies disk, even after its rate window ends.
    refresh(now, files) {
        const ready = new Set(files.filter(file => file.endsWith('.ready')));
        this.starts = this.starts.filter(start => start.at + minute > now
            || ready.has(start.file.slice(0, -4) + '.ready'));
    }

    // Return the first instant at which all four budgets allow this job.
    // Infinity means only a change to the spool or a reconnect can unblock it.
    eligibleAt(job, now) {
        if (this.starts.some(start => start.file === job.file)) return now;
        const available = (entries, limit) => entries.length < limit ? now
            : Math.min(...entries.map(({at}) => at + minute > now ? at + minute : Infinity));
        const bot = this.starts.filter(start => start.owner === job.owner);
        return Math.max(
            available(this.starts, 16),
            available(bot, 8),
            available(bot.filter(start => start.chat === job.chat), 4),
            available(this.starts.filter(start => start.requester === job.requester), 2)
        );
    }

    record(job) {
        const at = Date.now();
        if (this.starts.some(start => start.file === job.file)) return;
        const starts = [{...job, at}, ...this.starts];
        fs.writeFileSync(this.path + '.tmp', JSON.stringify(starts), {mode: 0o600});
        fs.renameSync(this.path + '.tmp', this.path);
        this.starts = starts;
    }
}

// Input is in spool order. Rotate bots first, then requesters within each bot.
// A requester's oldest eligible file wins, even after new arrivals.
class Rotation {
    lastOwner = null;
    lastRequester = new Map();

    next(queue) {
        const successor = (keys, last) => {
            const values = [...keys];
            if (last == null) return values[0];
            values.sort();
            return values.find(key => key > last) ?? values[0];
        };
        const owner = successor(queue.keys(), this.lastOwner);
        const users = queue.get(owner);
        const requester = successor(users.keys(), this.lastRequester.get(owner));
        this.lastOwner = owner;
        this.lastRequester.set(owner, requester);
        return users.get(requester);
    }
}

module.exports = {DispatchWindow, Rotation};

// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package capture

import (
	"context"
	"sync"

	"github.com/gorilla/websocket"
)

// wsLimits bounds concurrent capture WebSocket connections globally and per
// authenticated user/node. Tests may lower them on a gateway instance.
type wsLimits struct {
	global  int
	perUser int
	perNode int
}

func defaultWSLimits() wsLimits {
	return wsLimits{global: 32, perUser: 8, perNode: 4}
}

type wsLease struct {
	tracker *wsTracker
	user    string
	node    string
	once    sync.Once
	tracked *websocket.Conn
}

func (l *wsLease) release() {
	if l == nil || l.tracker == nil {
		return
	}
	l.once.Do(func() {
		tracker := l.tracker
		tracker.mu.Lock()
		defer tracker.mu.Unlock()
		if l.tracked != nil {
			delete(tracker.connections, l.tracked)
			l.tracked = nil
		}
		tracker.decrementLocked(l.user, l.node)
		tracker.notifyLocked()
	})
}

// wsTracker owns admission counts and the live upgraded connection set.
type wsTracker struct {
	mu          sync.Mutex
	limits      wsLimits
	total       int
	perUser     map[string]int
	perNode     map[string]int
	connections map[*websocket.Conn]struct{}
	changed     chan struct{}
	closed      bool
}

func newWSTracker(limits wsLimits) *wsTracker {
	return &wsTracker{
		limits:      limits,
		perUser:     map[string]int{},
		perNode:     map[string]int{},
		connections: map[*websocket.Conn]struct{}{},
		changed:     make(chan struct{}),
	}
}

func (t *wsTracker) notifyLocked() {
	close(t.changed)
	t.changed = make(chan struct{})
}

func (t *wsTracker) acquire(user, node string) (*wsLease, bool) {
	if t == nil {
		return &wsLease{}, true
	}
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.closed {
		return nil, false
	}
	if t.limits.global > 0 && t.total >= t.limits.global {
		return nil, false
	}
	if t.limits.perUser > 0 && t.perUser[user] >= t.limits.perUser {
		return nil, false
	}
	if t.limits.perNode > 0 && t.perNode[node] >= t.limits.perNode {
		return nil, false
	}
	t.total++
	t.perUser[user]++
	t.perNode[node]++
	return &wsLease{tracker: t, user: user, node: node}, true
}

func (t *wsTracker) decrementLocked(user, node string) {
	if t.total > 0 {
		t.total--
	}
	if t.perUser[user] > 0 {
		t.perUser[user]--
		if t.perUser[user] == 0 {
			delete(t.perUser, user)
		}
	}
	if t.perNode[node] > 0 {
		t.perNode[node]--
		if t.perNode[node] == 0 {
			delete(t.perNode, node)
		}
	}
}

func (t *wsTracker) track(lease *wsLease, connection *websocket.Conn) bool {
	if t == nil {
		return true
	}
	t.mu.Lock()
	if t.closed {
		t.mu.Unlock()
		_ = connection.Close()
		return false
	}
	t.connections[connection] = struct{}{}
	lease.tracked = connection
	t.mu.Unlock()
	return true
}

func (t *wsTracker) stopAdmissions() {
	if t == nil {
		return
	}
	t.mu.Lock()
	t.closed = true
	t.mu.Unlock()
}

func (t *wsTracker) closeAll() {
	if t == nil {
		return
	}
	t.mu.Lock()
	connections := make([]*websocket.Conn, 0, len(t.connections))
	for connection := range t.connections {
		connections = append(connections, connection)
	}
	t.mu.Unlock()
	for _, connection := range connections {
		_ = connection.Close()
	}
}

func (t *wsTracker) waitEmpty(ctx context.Context) {
	if t == nil {
		return
	}
	for {
		t.mu.Lock()
		if t.total == 0 {
			t.mu.Unlock()
			return
		}
		changed := t.changed
		t.mu.Unlock()
		select {
		case <-ctx.Done():
			return
		case <-changed:
		}
	}
}

func (t *wsTracker) activeCount() int {
	if t == nil {
		return 0
	}
	t.mu.Lock()
	defer t.mu.Unlock()
	return t.total
}

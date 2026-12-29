// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"errors"
	"sync"

	"github.com/SavEvens/TeraLab/agent/internal/network"
)

var errNodeAlreadyRunning = errors.New("node is already running")

// lifecycleGate is the reconciliation barrier. Lifecycle operations
// (start/stop/wipe/cleanup/ensure) enter as active operations; Reconcile waits
// until all active operations finish and then runs exclusively. New operations
// are not blocked while a reconcile is merely waiting (so an unrelated lab is
// never stalled behind a blocked start), but they do wait once the exclusive
// reconcile phase begins.
type lifecycleGate struct {
	once        sync.Once
	mu          sync.Mutex
	cond        *sync.Cond
	active      int
	reconciling bool
}

func (g *lifecycleGate) init() {
	g.once.Do(func() {
		g.cond = sync.NewCond(&g.mu)
	})
}

func (g *lifecycleGate) enterOperation() {
	g.init()
	g.mu.Lock()
	for g.reconciling {
		g.cond.Wait()
	}
	g.active++
	g.mu.Unlock()
}

func (g *lifecycleGate) leaveOperation() {
	g.init()
	g.mu.Lock()
	g.active--
	if g.active == 0 {
		g.cond.Broadcast()
	}
	g.mu.Unlock()
}

func (g *lifecycleGate) beginReconcile() {
	g.init()
	g.mu.Lock()
	for g.reconciling || g.active > 0 {
		g.cond.Wait()
	}
	g.reconciling = true
	g.mu.Unlock()
}

func (g *lifecycleGate) endReconcile() {
	g.init()
	g.mu.Lock()
	g.reconciling = false
	g.cond.Broadcast()
	g.mu.Unlock()
}

type startReservation struct {
	id    string
	labID string
}

// reserveStart claims one node ID before allocation or spawn. The caller holds
// the node/lab ownership lock and the reconciliation barrier.
func (m *Manager) reserveStart(spec Spec) (*startReservation, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	if existing, ok := m.nodes[spec.ID]; ok && existing.State == "running" {
		return nil, errNodeAlreadyRunning
	}
	if _, ok := m.starting[spec.ID]; ok {
		return nil, errNodeAlreadyRunning
	}
	if m.starting == nil {
		m.starting = map[string]*startReservation{}
	}
	reservation := &startReservation{id: spec.ID, labID: spec.LabID}
	m.starting[spec.ID] = reservation

	return reservation, nil
}

func (m *Manager) releaseStartReservation(id string, reservation *startReservation) {
	if reservation == nil {
		return
	}
	m.mu.Lock()
	if current, ok := m.starting[id]; ok && current == reservation {
		delete(m.starting, id)
	}
	m.mu.Unlock()
}

// recordEnsuredNetworks remembers active lab networks so link cleanup keeps
// their bridges and both host-uplink veth ends. Calls merge into the lab's
// active set; CleanupLab removes networks not referenced by running nodes.
func (m *Manager) recordEnsuredNetworks(labID string, networks []network.Network) {
	if labID == "" || len(networks) == 0 {
		return
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	if m.activeNetworks == nil {
		m.activeNetworks = map[string]map[string]network.Network{}
	}
	labNetworks := m.activeNetworks[labID]
	if labNetworks == nil {
		labNetworks = map[string]network.Network{}
		m.activeNetworks[labID] = labNetworks
	}
	for _, spec := range networks {
		if spec.ID == "" {
			continue
		}
		labNetworks[spec.ID] = spec
	}
}

func (m *Manager) pruneActiveNetworksForCleanupLocked(labID string) {
	networks := m.activeNetworks[labID]
	if networks == nil {
		return
	}
	runningBridges := map[string]bool{}
	for _, node := range m.nodes {
		if node.State != "running" || node.Spec.LabID != labID {
			continue
		}
		for _, bridge := range node.Spec.Networks {
			if bridge != "" {
				runningBridges[bridge] = true
			}
		}
	}
	for id := range networks {
		if !runningBridges[network.BridgeName(labID, id)] {
			delete(networks, id)
		}
	}
	if len(networks) == 0 {
		delete(m.activeNetworks, labID)
	}
}

func (m *Manager) pruneStaleActiveNetworks(keepLabIDs []string) {
	if keepLabIDs == nil {
		return
	}
	keep := make(map[string]bool, len(keepLabIDs))
	for _, labID := range keepLabIDs {
		if labID != "" {
			keep[labID] = true
		}
	}
	m.mu.Lock()
	defer m.mu.Unlock()
	runningLabs := map[string]bool{}
	for _, node := range m.nodes {
		if node.State == "running" && node.Spec.LabID != "" {
			runningLabs[node.Spec.LabID] = true
		}
	}
	for labID := range m.activeNetworks {
		if !keep[labID] && !runningLabs[labID] {
			delete(m.activeNetworks, labID)
		}
	}
}

func (m *Manager) activeNetworkLinksLocked(labID string, keep map[string]bool) {
	for lab, networks := range m.activeNetworks {
		if labID != "" && lab != labID {
			continue
		}
		for id, spec := range networks {
			keep[network.BridgeName(lab, id)] = true
			if spec.Type == network.NetworkTypeHost {
				keep[network.UplinkName(lab, id)] = true
				keep[network.UplinkPeerName(lab, id)] = true
			}
		}
	}
}

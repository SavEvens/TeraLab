// SPDX-License-Identifier: AGPL-3.0-or-later
// Copyright (C) 2026 TeraLab contributors

package engine

import (
	"fmt"
	"path/filepath"
)

type iolIDReservation struct {
	namespace string
	nodeID    string
	appID     int
	peerID    int
}

type vpcsMACReservation struct {
	scope  string
	nodeID string
	offset int
}

// iolNamespaceKey identifies the real per-uid socket namespace used by IOL's
// netio<uid> and netl1<uid> directories. Per-lab mode gives each lab a private
// namespace; rollback/shared-uid mode intentionally shares it across labs.
func iolNamespaceKey(identity labIdentity) string {
	return fmt.Sprintf("%s|%d", filepath.Clean(iolSocketRoot), identity.UID)
}

// reserveIOLIDs chooses a unique app/peer pair for one node inside the actual
// per-uid socket namespace. The stable hash is preferred, then deterministic
// probing finds the next pair whose two socket names are both free.
func (m *Manager) reserveIOLIDs(spec Spec, identity labIdentity) (int, int, *iolIDReservation, error) {
	namespace := iolNamespaceKey(identity)
	preferred := iolAppID(spec)
	m.idMu.Lock()
	defer m.idMu.Unlock()
	if m.iolIDs == nil {
		m.iolIDs = map[string]map[int]*iolIDReservation{}
	}
	used := m.iolIDs[namespace]
	if used == nil {
		used = map[int]*iolIDReservation{}
		m.iolIDs[namespace] = used
	}
	for offset := 0; offset < 1023; offset++ {
		appID := ((preferred - 1 + offset) % 1023) + 1
		peerID := iolPeerID(appID)
		if appID == peerID || used[appID] != nil || used[peerID] != nil {
			continue
		}
		reservation := &iolIDReservation{
			namespace: namespace,
			nodeID:    spec.ID,
			appID:     appID,
			peerID:    peerID,
		}
		used[appID] = reservation
		used[peerID] = reservation
		return appID, peerID, reservation, nil
	}

	return 0, 0, nil, fmt.Errorf(
		"%w: IOL application and peer identifier space is exhausted for uid %d",
		ErrEngineUnavailable,
		identity.UID,
	)
}

func (m *Manager) releaseIOLReservation(reservation *iolIDReservation) {
	if reservation == nil {
		return
	}
	m.idMu.Lock()
	defer m.idMu.Unlock()
	used := m.iolIDs[reservation.namespace]
	if used == nil {
		return
	}
	if used[reservation.appID] == reservation {
		delete(used, reservation.appID)
	}
	if used[reservation.peerID] == reservation {
		delete(used, reservation.peerID)
	}
	if len(used) == 0 {
		delete(m.iolIDs, reservation.namespace)
	}
}

func vpcsMACScope(spec Spec) string {
	if len(spec.Networks) > 0 && spec.Networks[0] != "" {
		return spec.Networks[0]
	}
	if spec.LabID != "" {
		return "lab:" + spec.LabID
	}

	return "node:" + spec.ID
}

// reserveVPCSMACOffset chooses a unique VPCS -m byte within the relevant L2
// bridge scope. The stable hash is preferred; probing wraps in the one-byte
// range and exhaustion fails closed.
func (m *Manager) reserveVPCSMACOffset(spec Spec) (int, *vpcsMACReservation, error) {
	scope := vpcsMACScope(spec)
	preferred := vpcsMACOffset(spec)
	m.idMu.Lock()
	defer m.idMu.Unlock()
	if m.vpcsMACs == nil {
		m.vpcsMACs = map[string]map[int]*vpcsMACReservation{}
	}
	used := m.vpcsMACs[scope]
	if used == nil {
		used = map[int]*vpcsMACReservation{}
		m.vpcsMACs[scope] = used
	}
	for offset := 0; offset < 256; offset++ {
		candidate := (preferred + offset) % 256
		if used[candidate] != nil {
			continue
		}
		reservation := &vpcsMACReservation{
			scope:  scope,
			nodeID: spec.ID,
			offset: candidate,
		}
		used[candidate] = reservation
		return candidate, reservation, nil
	}

	return 0, nil, fmt.Errorf(
		"%w: VPCS MAC offset space is exhausted on L2 scope %q",
		ErrEngineUnavailable,
		scope,
	)
}

func (m *Manager) releaseVPCSMACReservation(reservation *vpcsMACReservation) {
	if reservation == nil {
		return
	}
	m.idMu.Lock()
	defer m.idMu.Unlock()
	used := m.vpcsMACs[reservation.scope]
	if used == nil {
		return
	}
	if used[reservation.offset] == reservation {
		delete(used, reservation.offset)
	}
	if len(used) == 0 {
		delete(m.vpcsMACs, reservation.scope)
	}
}

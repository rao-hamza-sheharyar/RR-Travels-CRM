import { createServer } from 'node:http';
import { Server } from 'socket.io';

const port = Number(process.env.SOCKET_IO_PORT || 6001);
const allowedOrigin = process.env.APP_URL || 'https://crmrrtravels.co.uk';
const internalSecret = process.env.SOCKET_IO_INTERNAL_SECRET || '';
const onlineAgents = new Map();
const socketAgentIds = new Map();

// ACCURATE_SOCKET_PRESENCE_V2
// A short grace period avoids false offline/online
// events during normal browser refreshes.
const offlineTimers = new Map();

function onlineAgentList() {
    return [...onlineAgents.values()]
        .map((agent) => ({
            id: agent.id,
            agent_id: agent.id,
            user_id: agent.id,
            name: agent.name,
            role: agent.role,
            presence_status: 'online',
            connected_at: agent.connected_at,
            last_seen_at: agent.last_seen_at,
            connection_count: agent.sockets.size,
        }))
        .sort((a, b) => String(a.name).localeCompare(String(b.name)));
}

function emitPresence(io) {
    io.emit('presence-list', onlineAgentList());
}

function isAgentRole(role) {
    return String(role || '').toLowerCase() === 'agent';
}

function upsertAgentPresence(socket, user) {
    const payload = typeof user === 'object' ? user : { id: user };
    if (!payload?.id || !isAgentRole(payload.role)) return false;

    const agentId = String(payload.id);
    const now = new Date().toISOString();
    const existing = onlineAgents.get(agentId);

    const pendingOffline =
        offlineTimers.get(agentId);

    if (pendingOffline) {
        clearTimeout(pendingOffline);
        offlineTimers.delete(agentId);
    }

    if (existing) {
        existing.name = payload.name || existing.name || 'Agent';
        existing.last_seen_at = now;
        existing.sockets.add(socket.id);
    } else {
        onlineAgents.set(agentId, {
            id: payload.id,
            name: payload.name || 'Agent',
            role: 'Agent',
            connected_at: now,
            last_seen_at: now,
            sockets: new Set([socket.id]),
        });
    }

    socketAgentIds.set(socket.id, agentId);
    return true;
}

function removeAgentSocket(socketId) {
    const agentId = socketAgentIds.get(socketId);

    if (!agentId) {
        return;
    }

    socketAgentIds.delete(socketId);

    const agent = onlineAgents.get(agentId);

    if (!agent) {
        return;
    }

    agent.sockets.delete(socketId);
    agent.last_seen_at = new Date().toISOString();

    if (agent.sockets.size > 0) {
        return;
    }

    const existingTimer =
        offlineTimers.get(agentId);

    if (existingTimer) {
        clearTimeout(existingTimer);
    }

    const timer = setTimeout(() => {
        const latestAgent =
            onlineAgents.get(agentId);

        offlineTimers.delete(agentId);

        if (
            !latestAgent
            || latestAgent.sockets.size > 0
        ) {
            return;
        }

        onlineAgents.delete(agentId);
        emitPresence(io);
    }, 5000);

    offlineTimers.set(agentId, timer);
}

function parseJsonRequest(request) {
    return new Promise((resolve, reject) => {
        let body = '';
        request.on('data', (chunk) => {
            body += chunk;
        });
        request.on('end', () => {
            try {
                resolve(body ? JSON.parse(body) : {});
            } catch (error) {
                reject(error);
            }
        });
    });
}

const httpServer = createServer(async (request, response) => {
    if (request.method !== 'POST' || request.url !== '/broadcast') {
        response.writeHead(404);
        response.end('Not found');
        return;
    }

    if (internalSecret && request.headers['x-socket-secret'] !== internalSecret) {
        response.writeHead(403);
        response.end('Forbidden');
        return;
    }

    try {
        const { event, payload = {}, room = null } = await parseJsonRequest(request);

        if (!event) {
            response.writeHead(422);
            response.end('Missing event');
            return;
        }

        if (room) {
            io.to(room).emit(event, payload);
        } else {
            io.emit(event, payload);
        }

        response.writeHead(200, { 'Content-Type': 'application/json' });
        response.end(JSON.stringify({ broadcasted: true }));
    } catch {
        response.writeHead(400);
        response.end('Invalid JSON');
    }
});

const io = new Server(httpServer, {
    cors: {
        origin: allowedOrigin,
        credentials: true,
    },
    pingInterval: 25000,
    pingTimeout: 60000,
});

io.on('connection', (socket) => {
    socket.on('join-user', (user) => {
        const payload = typeof user === 'object' ? user : { id: user };
        if (!payload?.id) return;

        socket.join(`user:${payload.id}`);

        if (upsertAgentPresence(socket, payload)) {
            emitPresence(io);
        }
    });

    socket.on('presence-heartbeat', (user) => {
        if (upsertAgentPresence(socket, user)) {
            emitPresence(io);
        }
    });

    socket.on('join-role', (role) => {
        if (role) socket.join(`role:${role}`);
    });

    socket.on('join-conversation', (conversationId) => {
        if (conversationId) socket.join(`conversation:${conversationId}`);
    });

    socket.on('leave-conversation', (conversationId) => {
        if (conversationId) socket.leave(`conversation:${conversationId}`);
    });

    socket.on('typing-start', (payload) => {
        if (!payload?.conversationId) return;
        socket.to(`conversation:${payload.conversationId}`).emit('typing-indicator', {
            ...payload,
            isTyping: true,
        });
    });

    socket.on('typing-stop', (payload) => {
        if (!payload?.conversationId) return;
        socket.to(`conversation:${payload.conversationId}`).emit('typing-indicator', {
            ...payload,
            isTyping: false,
        });
    });

    socket.on('conversation-updated', (payload) => {
        io.emit('conversation-updated', payload);
    });

    socket.on('message-created', (payload) => {
        io.to(`conversation:${payload?.conversation_id}`).emit('message-created', payload);
        io.emit('conversation-updated', payload?.conversation || payload);
    });

    socket.on('request-presence', () => {
        socket.emit('presence-list', onlineAgentList());
    });

    socket.on('disconnect', () => {
        removeAgentSocket(socket.id);
    });
});

httpServer.listen(port, () => {
    console.log(`RR Travels Socket.IO realtime server listening on ${port}`);
});

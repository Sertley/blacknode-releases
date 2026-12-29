/*
 * Maakt uit de openbare kaart van Common Crawl (wie linkt naar wie, per domein) een opzoeklijst van backlinks.
 *
 *   links <vertices.gz> <ranks.gz> <edges.gz> <uitvoermap>
 *
 * Alleen domeinen die voor Nederland en Belgie tellen: .nl en .be zelf, en elk ander domein waar minstens NEAR .nl- of
 * .be-domeinen naartoe linken. Per domein de sterkste verwijzers (CAP, of CAP_FAR voor een domein buiten .nl en .be);
 * is er geen plek voor alle, dan gaat een .nl of .be voor op een tien keer sterker domein van elders.
 *
 * Uitvoer: SHARDS bestanden (000.gz ...), met regels als
 *
 *   domein <tab> aantal verwijzers <tab> 35 sterk.nl ook-sterk.com 62 zwakker.be 99 onbekend.nl
 *
 * Het getal geldt voor de domeinen erna en is 10 x log10 van de plek op de ranglijst: 30 = plek 1000, 60 = plek een
 * miljoen, 99 = staat er niet op. Een los getal is dus nooit een domein (daar zit altijd een punt in).
 *
 * In welk bestand een domein staat: fnv1a32(domein) % SHARDS. BlackNode rekent dat zelf ook uit.
 * De kaart is te groot om te laden (2 miljard regels), dus we lezen hem twee keer achter elkaar door.
 */
#include <math.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <zlib.h>

#define SHARDS 192 /* Ook DELEN in .github/workflows/links.yml. GitHub staat 1000 bestanden per release toe. */
#define CAP 300
#define CAP_FAR 150
#define NEAR 2
#define UNKNOWN 99
#define RANKED 20000000u /* Verder naar achteren zegt de plek niets meer. */

static char *names;
static uint64_t *at;
static uint32_t *indegree, *slot, *kept;
static uint16_t *filled;
static uint8_t *score, *near; /* near: hoeveel .nl- en .be-domeinen ernaartoe linken, hooguit NEAR. */
static uint32_t nodes;

static void die(const char *what) { fprintf(stderr, "Mislukt: %s\n", what); exit(1); }

static void *room(uint64_t count, size_t size) {
    void *p = calloc(count ? count : 1, size);
    if (!p) die("te weinig geheugen");
    return p;
}

/* Uitpakken in een eigen proces: dan gebeurt dat op een andere processor dan het rekenen. */
static FILE *open_gz(const char *path) {
    char command[4200];
    if (strchr(path, '\'') || strlen(path) > 4000) die("ongeldig pad");
    snprintf(command, sizeof command, "gzip -dc '%s'", path);
    FILE *f = popen(command, "r");
    if (!f) die(path);
    setvbuf(f, NULL, _IOFBF, 1 << 20);
    return f;
}

static void close_gz(FILE *f, const char *path) {
    if (pclose(f) != 0) die(path); /* Afgebroken download: liever geen lijst dan een halve. */
}

static void load_names(const char *path) {
    FILE *f = open_gz(path);
    uint64_t size = 1ull << 30, used = 0;
    uint32_t space = 1u << 26;
    names = malloc(size);
    at = malloc(((uint64_t)space + 1) * sizeof *at);
    if (!names || !at) die("te weinig geheugen");
    char *line = NULL;
    size_t cap = 0;
    while (getline(&line, &cap, f) > 0) {
        char *name = strchr(line, '\t');
        if (!name || strtoul(line, NULL, 10) != nodes) die("onverwachte lijst met domeinen");
        name++;
        size_t length = strcspn(name, "\t\n");
        if (nodes == space) {
            space += space / 2;
            if (!(at = realloc(at, ((uint64_t)space + 1) * sizeof *at))) die("te weinig geheugen");
        }
        if (used + length + 1 > size) {
            size += size / 2;
            if (!(names = realloc(names, size))) die("te weinig geheugen");
        }
        at[nodes++] = used;
        memcpy(names + used, name, length);
        used += length;
        names[used++] = 0;
    }
    free(line);
    close_gz(f, path);
}

static int64_t find(const char *name) {
    int64_t low = 0, high = (int64_t)nodes - 1;
    while (low <= high) {
        int64_t middle = (low + high) / 2;
        int c = strcmp(names + at[middle], name);
        if (c == 0) return middle;
        if (c < 0) low = middle + 1; else high = middle - 1;
    }
    return -1;
}

static void load_ranks(const char *path) {
    FILE *f = open_gz(path);
    char *line = NULL;
    size_t cap = 0;
    uint32_t found = 0, seen = 0;
    score = room(nodes, 1);
    memset(score, UNKNOWN, nodes);
    while (getline(&line, &cap, f) > 0) {
        if (line[0] == '#') continue;
        uint32_t position = (uint32_t)strtoul(line, NULL, 10);
        if (seen >= RANKED) continue; /* Wel uitlezen, zodat een kapot bestand opvalt. */
        seen++;
        char *name = line;
        for (int i = 0; i < 4 && name; i++) if ((name = strchr(name, '\t'))) name++;
        if (!name) die("onverwachte ranglijst");
        name[strcspn(name, "\t\n")] = 0;
        int64_t id = find(name);
        if (id >= 0 && position) { score[id] = (uint8_t)lround(10 * log10(position)); found++; }
    }
    free(line);
    close_gz(f, path);
    if (found < seen / 10 * 9) die("de ranglijst past niet bij de lijst met domeinen");
}

static int local(uint32_t id) {
    const char *name = names + at[id];
    return !strncmp(name, "nl.", 3) || !strncmp(name, "be.", 3);
}

static uint32_t limit(uint32_t to) { return local(to) ? CAP : CAP_FAR; }

static int weight(uint32_t id) { return score[id] - (local(id) ? 10 : 0); }

static void keep(uint32_t from, uint32_t to) {
    uint32_t *heap = kept + slot[to];
    uint32_t n = filled[to], i;
    if (n < limit(to)) { /* Achteraan erbij en omhoog: de zwakste staat bovenaan de hoop. */
        for (i = n; i && weight(heap[(i - 1) / 2]) < weight(from); i = (i - 1) / 2) heap[i] = heap[(i - 1) / 2];
        heap[i] = from;
        filled[to]++;
    } else if (weight(from) < weight(heap[0])) {
        for (i = 0;;) {
            uint32_t child = 2 * i + 1;
            if (child >= n) break;
            if (child + 1 < n && weight(heap[child + 1]) > weight(heap[child])) child++;
            if (weight(heap[child]) <= weight(from)) break;
            heap[i] = heap[child];
            i = child;
        }
        heap[i] = from;
    }
}

static void edges(const char *path, int second) {
    FILE *f = open_gz(path);
    uint64_t a = 0, x = 0, lines = 0;
    uint32_t last = UINT32_MAX;
    int c, is_local = 0;
    while ((c = getc_unlocked(f)) != EOF) {
        if (c >= '0' && c <= '9') { x = x * 10 + (uint64_t)(c - '0'); continue; }
        if (c == '\t') { a = x; x = 0; continue; }
        if (c != '\n' || a >= nodes || x >= nodes) die("onverwachte regel in de kaart");
        lines++;
        if (a != x) {
            if (second) {
                if (near[x] >= NEAR) keep((uint32_t)a, (uint32_t)x);
            } else {
                if (a != last) { last = (uint32_t)a; is_local = local(last); }
                indegree[x]++;
                if (is_local && near[x] < NEAR) near[x]++;
            }
        }
        a = x = 0;
    }
    close_gz(f, path);
    fprintf(stderr, "%llu links gelezen\n", (unsigned long long)lines);
}

/* nl.voorbeeld wordt voorbeeld.nl */
static char *forward(uint32_t id, char *out) {
    const char *name = names + at[id];
    size_t end = strlen(name);
    char *p = out;
    if (end > 255) end = 255;
    while (end) {
        size_t start = end;
        while (start && name[start - 1] != '.') start--;
        memcpy(p, name + start, end - start);
        p += end - start;
        if (!start) break;
        *p++ = '.';
        end = start - 1;
    }
    *p = 0;
    return out;
}

static int by_score(const void *a, const void *b) {
    uint32_t x = *(const uint32_t *)a, y = *(const uint32_t *)b;
    return score[x] != score[y] ? score[x] - score[y] : (x > y) - (x < y);
}

int main(int argc, char **argv) {
    if (argc != 5) die("gebruik: links vertices.gz ranks.gz edges.gz map");
    load_names(argv[1]);
    fprintf(stderr, "%u domeinen\n", nodes);
    load_ranks(argv[2]);
    indegree = room(nodes, sizeof *indegree);
    near = room(nodes, 1);
    edges(argv[3], 0);

    slot = room(nodes, sizeof *slot);
    filled = room(nodes, sizeof *filled);
    uint64_t total = 0, targets = 0;
    for (uint32_t i = 0; i < nodes; i++) {
        if (indegree[i] && local(i)) near[i] = NEAR;
        if (near[i] < NEAR) continue;
        slot[i] = (uint32_t)total;
        total += indegree[i] < limit(i) ? indegree[i] : limit(i);
        targets++;
    }
    if (total > UINT32_MAX) die("te veel links");
    fprintf(stderr, "%llu domeinen met samen %llu links in de lijst\n", (unsigned long long)targets, (unsigned long long)total);
    kept = room(total, sizeof *kept);
    edges(argv[3], 1);

    static gzFile out[SHARDS];
    char path[4200], name[300];
    for (int i = 0; i < SHARDS; i++) {
        snprintf(path, sizeof path, "%s/%03d.gz", argv[4], i);
        if (!(out[i] = gzopen(path, "wb6"))) die(path);
    }
    for (uint32_t i = 0; i < nodes; i++) {
        if (near[i] < NEAR) continue;
        qsort(kept + slot[i], filled[i], sizeof *kept, by_score);
        forward(i, name);
        uint32_t hash = 2166136261u;
        for (char *p = name; *p; p++) hash = (hash ^ (uint8_t)*p) * 16777619u;
        gzFile shard = out[hash % SHARDS];
        gzprintf(shard, "%s\t%u\t", name, indegree[i]);
        int last = -1;
        for (uint32_t k = 0; k < filled[i]; k++) {
            uint32_t from = kept[slot[i] + k];
            if (score[from] != last) gzprintf(shard, "%s%d", k ? " " : "", last = score[from]);
            gzprintf(shard, " %s", forward(from, name));
        }
        gzputc(shard, '\n');
    }
    for (int i = 0; i < SHARDS; i++) if (gzclose(out[i]) != Z_OK) die("wegschrijven");
    return 0;
}

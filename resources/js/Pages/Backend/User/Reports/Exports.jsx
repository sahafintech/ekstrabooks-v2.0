import React, { useEffect, useMemo, useState } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { SidebarInset } from "@/Components/ui/sidebar";
import PageHeader from "@/Components/PageHeader";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import { Progress } from "@/Components/ui/progress";
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from "@/Components/ui/table";
import { Toaster } from "@/Components/ui/toaster";
import { useToast } from "@/hooks/use-toast";
import { Download, RefreshCw } from "lucide-react";

const statusBadge = (status) => {
    const map = {
        pending: { label: "Pending", className: "border-amber-500 text-amber-700" },
        processing: { label: "Processing", className: "border-blue-500 text-blue-700" },
        ready: { label: "Ready", className: "border-green-600 text-green-700" },
        failed: { label: "Failed", className: "border-red-500 text-red-700" },
    };
    const config = map[status] || { label: status, className: "" };
    return (
        <Badge variant="outline" className={config.className}>
            {config.label}
        </Badge>
    );
};

function ExportProgress({ item }) {
    const percent = item.progress ?? 0;
    const isActive = ["pending", "processing"].includes(item.status);

    if (item.status === "ready") {
        return (
            <div className="min-w-[140px]">
                <Progress value={100} className="h-2" />
                <div className="mt-1 text-xs text-muted-foreground">100%</div>
            </div>
        );
    }

    if (item.status === "failed") {
        return <span className="text-sm text-muted-foreground">—</span>;
    }

    return (
        <div className="min-w-[140px]">
            <Progress value={isActive ? Math.max(percent, item.status === "pending" ? 2 : 5) : percent} className="h-2" />
            <div className="mt-1 text-xs text-muted-foreground">
                {percent}%
                {item.total_rows != null
                    ? ` · ${item.processed_rows || 0}/${item.total_rows}`
                    : null}
            </div>
        </div>
    );
}

export default function Exports({ exports: initialExports = [], meta = {} }) {
    const { flash = {} } = usePage().props;
    const { toast } = useToast();
    const [currentPage, setCurrentPage] = useState(meta.current_page || 1);
    const [exports, setExports] = useState(initialExports);

    useEffect(() => {
        setExports(initialExports);
    }, [initialExports]);

    useEffect(() => {
        if (flash?.success) {
            toast({ title: "Success", description: flash.success });
        }
        if (flash?.error) {
            toast({ title: "Error", description: flash.error, variant: "destructive" });
        }
    }, [flash, toast]);

    const hasActiveExports = useMemo(
        () => (exports || []).some((item) => ["pending", "processing"].includes(item.status)),
        [exports]
    );

    useEffect(() => {
        if (!hasActiveExports) {
            return undefined;
        }

        let cancelled = false;

        const poll = async () => {
            try {
                const response = await fetch(route("reports.exports.progress"), {
                    headers: {
                        Accept: "application/json",
                        "X-Requested-With": "XMLHttpRequest",
                    },
                    credentials: "same-origin",
                });

                if (!response.ok) {
                    return;
                }

                const payload = await response.json();
                if (cancelled || !Array.isArray(payload.exports)) {
                    return;
                }

                setExports((current) => {
                    const byId = new Map(payload.exports.map((item) => [item.id, item]));
                    return current.map((item) => byId.get(item.id) || item);
                });

                const stillActive = payload.exports.some((item) =>
                    ["pending", "processing"].includes(item.status)
                );

                if (!stillActive) {
                    router.reload({ only: ["exports", "meta"], preserveScroll: true });
                }
            } catch (error) {
                // Keep last known state; next tick retries.
            }
        };

        poll();
        const timer = setInterval(poll, 1500);

        return () => {
            cancelled = true;
            clearInterval(timer);
        };
    }, [hasActiveExports]);

    const handlePageChange = (page) => {
        setCurrentPage(page);
        router.get(
            route("reports.exports.index"),
            { page },
            { preserveState: true, preserveScroll: true }
        );
    };

    return (
        <AuthenticatedLayout>
            <Toaster />
            <SidebarInset>
                <div className="main-content">
                    <PageHeader
                        page="My Exports"
                        subpage="Reports"
                        url="reports.exports.index"
                    />
                    <div className="p-4">
                        <div className="mb-4 flex items-center justify-between gap-3">
                            <p className="text-sm text-muted-foreground">
                                Excel (XLSX) and CSV exports for large date ranges are prepared in the background. Progress updates live while processing.
                            </p>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    router.reload({
                                        only: ["exports", "meta"],
                                        preserveScroll: true,
                                    })
                                }
                            >
                                <RefreshCw className="mr-2 h-4 w-4" />
                                Refresh
                            </Button>
                        </div>

                        <div className="rounded-md border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Type</TableHead>
                                        <TableHead>Format</TableHead>
                                        <TableHead>Date Range</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Progress</TableHead>
                                        <TableHead>Rows</TableHead>
                                        <TableHead>Created</TableHead>
                                        <TableHead className="text-right">Action</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {(exports || []).length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={8} className="h-24 text-center text-muted-foreground">
                                                No exports yet. Start one from General Journal or Ledger.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        exports.map((item) => (
                                            <TableRow key={item.id}>
                                                <TableCell className="font-medium">
                                                    {item.type_label}
                                                    {item.file_name ? (
                                                        <div className="text-xs text-muted-foreground mt-1">
                                                            {item.file_name}
                                                        </div>
                                                    ) : null}
                                                    {item.error ? (
                                                        <div className="text-xs text-red-600 mt-1">
                                                            {item.error}
                                                        </div>
                                                    ) : null}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant="outline">
                                                        {(item.format || "csv").toUpperCase()}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    {(item.filters?.start_date || "—") +
                                                        " → " +
                                                        (item.filters?.end_date || "—")}
                                                </TableCell>
                                                <TableCell>{statusBadge(item.status)}</TableCell>
                                                <TableCell>
                                                    <ExportProgress item={item} />
                                                </TableCell>
                                                <TableCell>
                                                    {item.row_count ?? item.total_rows ?? "—"}
                                                </TableCell>
                                                <TableCell>{item.created_at || "—"}</TableCell>
                                                <TableCell className="text-right">
                                                    {item.downloadable && item.download_url ? (
                                                        <Button variant="outline" size="sm" asChild>
                                                            <a href={item.download_url}>
                                                                <Download className="mr-2 h-4 w-4" />
                                                                Download
                                                            </a>
                                                        </Button>
                                                    ) : (
                                                        <span className="text-sm text-muted-foreground">
                                                            {item.status === "failed"
                                                                ? "Unavailable"
                                                                : "Working…"}
                                                        </span>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {meta?.last_page > 1 ? (
                            <div className="mt-4 flex items-center justify-between">
                                <p className="text-sm text-muted-foreground">
                                    Showing {meta.from || 0} to {meta.to || 0} of {meta.total || 0}
                                </p>
                                <div className="flex gap-2">
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={currentPage <= 1}
                                        onClick={() => handlePageChange(currentPage - 1)}
                                    >
                                        Previous
                                    </Button>
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        disabled={currentPage >= meta.last_page}
                                        onClick={() => handlePageChange(currentPage + 1)}
                                    >
                                        Next
                                    </Button>
                                </div>
                            </div>
                        ) : null}

                        <div className="mt-6 flex gap-3 text-sm">
                            <Link href={route("reports.journal")} className="text-primary underline">
                                General Journal
                            </Link>
                            <Link href={route("reports.ledger")} className="text-primary underline">
                                Ledger
                            </Link>
                        </div>
                    </div>
                </div>
            </SidebarInset>
        </AuthenticatedLayout>
    );
}

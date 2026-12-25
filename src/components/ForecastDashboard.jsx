import React, { useState, useEffect, useCallback } from 'react';
import {
  Sparkles,
  Brain,
  Calendar,
  AlertTriangle,
  ShieldAlert,
  ShieldCheck,
  RefreshCw,
  Eye,
  EyeOff,
  ChevronDown,
  ChevronUp,
  HeartPulse,
  Info,
  Activity,
  Moon,
  CheckCircle2
} from 'lucide-react';

/**
 * Format date or day string into friendly, empathetic labels
 */
function formatForecastDay(dayStr, index) {
  if (!dayStr) {
    const rel = index === 0 ? 'Tomorrow' : `Day ${index + 1}`;
    return { title: rel, subDate: '' };
  }

  // Handle ISO date format like "2026-11-01"
  if (/^\d{4}-\d{2}-\d{2}$/.test(dayStr.trim())) {
    const parts = dayStr.trim().split('-');
    const year = parseInt(parts[0], 10);
    const month = parseInt(parts[1], 10) - 1;
    const day = parseInt(parts[2], 10);
    const d = new Date(year, month, day);
    const dayName = d.toLocaleDateString([], { weekday: 'short' });
    const monthName = d.toLocaleDateString([], { month: 'short' });
    const relTag = index === 0 ? 'Tomorrow' : (index === 1 ? 'In 2 Days' : 'In 3 Days');
    return {
      title: `${relTag} (${dayName})`,
      subDate: `${monthName} ${day}`
    };
  }

  // Handle plain day names or relative strings
  const relTag = index === 0 ? 'Tomorrow' : (index === 1 ? 'Day 2' : 'Day 3');
  return {
    title: `${relTag} • ${dayStr}`,
    subDate: ''
  };
}

/**
 * Helper to select empathetic icon and color palette based on mood text
 */
function getMoodVisuals(mood = '') {
  const m = mood.toLowerCase();
  if (m.includes('calm') || m.includes('peace') || m.includes('serene')) {
    return {
      emoji: '😌',
      badgeBg: '#d1fae5',
      badgeColor: '#065f46',
      badgeBorder: '#a7f3d0',
      cardBorder: '#a7f3d0',
      label: 'Regulated & Calm'
    };
  }
  if (m.includes('happy') || m.includes('bright') || m.includes('content') || m.includes('engaged')) {
    return {
      emoji: '😊',
      badgeBg: '#fef3c7',
      badgeColor: '#92400e',
      badgeBorder: '#fde68a',
      cardBorder: '#fde68a',
      label: 'Bright & Positive'
    };
  }
  if (m.includes('overload') || m.includes('meltdown') || m.includes('aggress')) {
    return {
      emoji: '💥',
      badgeBg: '#ffe4e6',
      badgeColor: '#9f1239',
      badgeBorder: '#fecdd3',
      cardBorder: '#fda4af',
      label: 'High Sensory Alert'
    };
  }
  if (m.includes('anxiety') || m.includes('tense') || m.includes('nervous')) {
    return {
      emoji: '😰',
      badgeBg: '#ede9fe',
      badgeColor: '#5b21b6',
      badgeBorder: '#ddd6fe',
      cardBorder: '#c4b5fd',
      label: 'Sensory Tension'
    };
  }
  if (m.includes('hyper') || m.includes('active') || m.includes('energy')) {
    return {
      emoji: '⚡',
      badgeBg: '#ffedd5',
      badgeColor: '#9a3412',
      badgeBorder: '#fed7aa',
      cardBorder: '#fdba74',
      label: 'High Motor Drive'
    };
  }
  if (m.includes('seek') || m.includes('stimming')) {
    return {
      emoji: '✨',
      badgeBg: '#cffafe',
      badgeColor: '#155e75',
      badgeBorder: '#a5f3fc',
      cardBorder: '#67e8f9',
      label: 'Sensory Seeking'
    };
  }
  if (m.includes('withdrawn') || m.includes('low') || m.includes('fatigue')) {
    return {
      emoji: '😶',
      badgeBg: '#f1f5f9',
      badgeColor: '#475569',
      badgeBorder: '#cbd5e1',
      cardBorder: '#cbd5e1',
      label: 'Low Energy / Rest'
    };
  }
  return {
    emoji: '🌸',
    badgeBg: '#ede9fe',
    badgeColor: '#4338ca',
    badgeBorder: '#c7d2fe',
    cardBorder: '#c7d2fe',
    label: 'Observation Mode'
  };
}

/**
 * Helper to assess risk severity for empathetic iconography
 */
function getRiskVisuals(risk = '', riskLevel = '') {
  const level = (riskLevel || '').toLowerCase();
  const r = risk.toLowerCase();
  if (level === 'low' || (!level && (r.includes('low') || r.includes('none') || r.includes('minimal')))) {
    return {
      icon: ShieldCheck,
      color: '#059669',
      bg: '#ecfdf5',
      border: '#a7f3d0',
      tag: 'Low Risk'
    };
  }
  if (level === 'high' || (!level && (r.includes('high') || r.includes('severe') || r.includes('overload') || r.includes('meltdown')))) {
    return {
      icon: ShieldAlert,
      color: '#e11d48',
      bg: '#fff1f2',
      border: '#fecdd3',
      tag: 'High Risk'
    };
  }
  return {
    icon: AlertTriangle,
    color: '#d97706',
    bg: '#fffbeb',
    border: '#fde68a',
    tag: 'Moderate'
  };
}

/**
 * ForecastDashboard Component
 * 90-Day (3-Month) Longitudinal Synthesis that uses active_challenges and
 * diagnostic_summary analytically rather than echoing them verbatim.
 */
export default function ForecastDashboard({ childName = 'Zeba', className = '' }) {
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState(null);

  // Option to display / expand analysis card (defaults to true)
  const [showAnalysis, setShowAnalysis] = useState(() => {
    try {
      const saved = localStorage.getItem('zlife_show_ai_analysis');
      return saved !== null ? JSON.parse(saved) : true;
    } catch {
      return true;
    }
  });

  const toggleAnalysisOption = () => {
    setShowAnalysis((prev) => {
      const next = !prev;
      try {
        localStorage.setItem('zlife_show_ai_analysis', JSON.stringify(next));
      } catch (e) {
        console.warn('Could not save analysis view preference', e);
      }
      return next;
    });
  };

  const fetchForecast = useCallback(async (isRefresh = false) => {
    try {
      if (isRefresh) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
      setError(null);

      const endpoint = `api/get_app_forecast.php${isRefresh ? '?refresh=1' : ''}`;
      const response = await fetch(endpoint, {
        headers: {
          Accept: 'application/json'
        },
        credentials: 'include'
      });

      if (!response.ok) {
        throw new Error(`HTTP Error ${response.status}`);
      }

      const headerSource = response.headers.get('X-Forecast-Source');
      const headerModel = response.headers.get('X-Forecast-Model');
      const json = await response.json();

      const normalized = {
        current_analysis: json.current_analysis ?? json.data?.current_analysis ?? '',
        key_findings: json.key_findings ?? json.data?.key_findings ?? [],
        mood_forecast: json.mood_forecast ?? json.data?.mood_forecast ?? [],
        active_challenges: json.active_challenges ?? json.data?.active_challenges ?? [],
        days_analyzed: json.days_analyzed ?? json.data?.days_analyzed ?? 0,
        period_days: json.period_days ?? json.data?.period_days ?? 90,
        date_range: json.date_range ?? json.data?.date_range ?? null,
        key_metrics: json.key_metrics ?? json.data?.key_metrics ?? null,
        forecast_source: json.forecast_source ?? headerSource ?? 'gemini',
        model_used: json.model_used ?? headerModel ?? '',
        fallback_reason: json.fallback_reason ?? null
      };

      setData(normalized);
    } catch (err) {
      console.error('Forecast fetch failed:', err);
      setError(err.message || 'Unable to load behavioral forecast.');
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    fetchForecast(false);
  }, [fetchForecast]);

  const keyFindings = data?.key_findings || [];
  const keyMetrics = data?.key_metrics || null;
  const daysAnalyzed = data?.days_analyzed ?? 0;
  const periodDays = data?.period_days ?? 90;
  const isFallback = data?.forecast_source === 'heuristic-fallback';
  const dateRange = data?.date_range;

  return (
    <section
      className={`card-section card-ai-forecast forecast-dashboard-section ${className}`}
      id="forecast-dashboard"
      aria-label="Behavioral Mood & Sensory Forecast"
    >
      {/* 1. SECTION HEADER (Fully Responsive on Mobile & Desktop) */}
      <div className="forecast-header-row">
        <div className="forecast-header-main">
          <div className="forecast-brain-badge">
            <Brain size={25} />
          </div>
          <div className="forecast-title-block">
            <div className="forecast-title-row">
              <h2 className="forecast-main-title">
                AI Behavioral & Mood Forecast
              </h2>
              <span className="forecast-days-pill">
                <Sparkles size={11} /> {periodDays}-Day ({daysAnalyzed} Logs) Synthesis
              </span>
            </div>
            <p className="forecast-main-subtitle">
              3-month autonomic trajectory & trigger prevention for <strong>{childName}</strong>
            </p>
          </div>
        </div>

        {/* Action Buttons: Display Option Toggle & Refresh (Full-width bar on mobile) */}
        <div className="forecast-header-actions">
          {/* Option Button to Display/Hide Analysis (Task 3 requirement) */}
          <button
            type="button"
            onClick={toggleAnalysisOption}
            id="toggle-analysis-btn"
            className="forecast-toggle-btn"
            style={{
              background: showAnalysis ? '#ffffff' : '#f5f3ff'
            }}
            title={showAnalysis ? 'Hide Nervous System Analysis' : 'Display Nervous System Analysis'}
          >
            {showAnalysis ? (
              <>
                <EyeOff size={14} />
                <span>Hide Analysis</span>
                <ChevronUp size={14} style={{ opacity: 0.7 }} />
              </>
            ) : (
              <>
                <Eye size={14} />
                <span>Display Analysis</span>
                <ChevronDown size={14} style={{ opacity: 0.7 }} />
              </>
            )}
          </button>

          {/* Refresh Button */}
          <button
            type="button"
            onClick={() => fetchForecast(true)}
            disabled={loading || refreshing}
            id="refresh-forecast-btn"
            className="forecast-refresh-btn"
            style={{
              cursor: loading || refreshing ? 'not-allowed' : 'pointer',
              opacity: loading || refreshing ? 0.6 : 1
            }}
            title="Re-run forecast analysis on latest 90-day (3-month) logs and clinical profile"
          >
            <RefreshCw
              size={15}
              style={{
                animation: refreshing ? 'spin 1s linear infinite' : 'none'
              }}
            />
          </button>
        </div>
      </div>

      {/* 2. LOADING STATE */}
      {loading && (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '16px', padding: '8px 0' }}>
          <div
            style={{
              background: '#ffffff',
              borderRadius: '20px',
              padding: '24px 22px',
              border: '1.5px solid #ddd6fe',
              boxShadow: '0 4px 12px rgba(109, 40, 217, 0.05)',
              display: 'flex',
              flexDirection: 'column',
              gap: '12px'
            }}
          >
            <div style={{ height: '16px', background: '#ede9fe', borderRadius: '6px', width: '35%' }} />
            <div style={{ height: '14px', background: '#f5f3ff', borderRadius: '6px', width: '100%' }} />
            <div style={{ height: '14px', background: '#f5f3ff', borderRadius: '6px', width: '85%' }} />
          </div>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, minmax(0, 1fr))', gap: '14px' }}>
            {[1, 2, 3].map((n) => (
              <div
                key={n}
                style={{
                  background: '#ffffff',
                  borderRadius: '20px',
                  padding: '20px',
                  border: '1.5px solid #e2e8f0',
                  height: '190px'
                }}
              />
            ))}
          </div>
        </div>
      )}

      {/* 3. ERROR STATE */}
      {error && !loading && (
        <div
          style={{
            background: '#fff1f2',
            border: '1.5px solid #fecdd3',
            borderRadius: '18px',
            padding: '18px 22px',
            color: '#9f1239',
            display: 'flex',
            alignItems: 'flex-start',
            gap: '14px',
            marginBottom: '18px'
          }}
        >
          <AlertTriangle size={22} style={{ color: '#e11d48', flexShrink: 0, marginTop: '2px' }} />
          <div style={{ flex: 1, fontSize: '0.9rem' }}>
            <strong style={{ display: 'block', marginBottom: '3px' }}>Unable to load forecast</strong>
            <p style={{ margin: 0, color: '#be123c', fontSize: '0.84rem', lineHeight: '1.45' }}>{error}</p>
            <button
              type="button"
              onClick={() => fetchForecast(true)}
              style={{
                marginTop: '10px',
                background: '#ffffff',
                border: '1px solid #fda4af',
                color: '#be123c',
                padding: '5px 14px',
                borderRadius: '8px',
                fontSize: '0.8rem',
                fontWeight: '700',
                cursor: 'pointer'
              }}
            >
              Try Again
            </button>
          </div>
        </div>
      )}

      {/* 4. MAIN CONTENT AREA */}
      {data && !loading && (
        <div>
          {/* Fallback Warning Banner if Gemini API is unavailable / key rejected */}
          {isFallback && (
            <div
              style={{
                background: '#fffbeb',
                border: '1.5px solid #fde68a',
                borderRadius: '14px',
                padding: '12px 16px',
                marginBottom: '16px',
                color: '#92400e',
                display: 'flex',
                alignItems: 'flex-start',
                gap: '10px',
                fontSize: '0.8rem',
                lineHeight: '1.45'
              }}
              role="alert"
            >
              <AlertTriangle size={18} style={{ color: '#d97706', flexShrink: 0, marginTop: '1px' }} />
              <div>
                <strong style={{ display: 'block', marginBottom: '2px' }}>
                  Live Gemini AI unavailable — showing data-driven heuristic analysis
                </strong>
                <span>
                  {data.fallback_reason || 'Check GEMINI_API_KEY configuration in .env.'}
                </span>
              </div>
            </div>
          )}

          {/* Card: Current Nervous System Analysis */}
          {showAnalysis && (
            <div
              className="forecast-analysis-card"
              id="current-analysis-card"
            >
              {/* Card Subheader */}
              <div className="forecast-analysis-subheader">
                <div className="forecast-analysis-title-wrap">
                  <span className="forecast-pulse-icon">
                    <HeartPulse size={18} />
                  </span>
                  <span className="forecast-analysis-title-text">
                    Current Nervous System State ({periodDays}-Day Trajectory)
                  </span>
                </div>

                <span
                  className="forecast-autonomic-badge"
                  style={isFallback ? { background: '#fef3c7', color: '#92400e', borderColor: '#fde68a' } : undefined}
                >
                  <Activity size={13} /> {isFallback ? 'Heuristic Mode' : (data.model_used || 'Gemini Synthesis')}
                </span>
              </div>

              {/* Analysis Body - Clinical Synthesis */}
              <div className="forecast-analysis-body">
                <p className="forecast-analysis-text">
                  {data.current_analysis || 'No behavioral analysis recorded.'}
                </p>
              </div>

              {/* Computed 90-Day vs 7-Day Trend Metrics */}
              {keyMetrics && daysAnalyzed > 0 && (
                <div
                  style={{
                    marginTop: '14px',
                    display: 'grid',
                    gridTemplateColumns: 'repeat(auto-fit, minmax(145px, 1fr))',
                    gap: '8px'
                  }}
                >
                  {keyMetrics.avg_sleep_90d !== null && (
                    <div
                      style={{
                        background: '#f8fafc',
                        border: '1px solid #e2e8f0',
                        borderRadius: '12px',
                        padding: '10px 12px'
                      }}
                    >
                      <div style={{ display: 'flex', alignItems: 'center', gap: '5px', fontSize: '0.68rem', fontWeight: '800', color: '#64748b', textTransform: 'uppercase' }}>
                        <Moon size={12} color="#6366f1" /> Sleep (7d vs 90d)
                      </div>
                      <div style={{ fontSize: '0.96rem', fontWeight: '800', color: '#0f172a', marginTop: '3px' }}>
                        {keyMetrics.avg_sleep_7d ?? keyMetrics.avg_sleep_90d}h
                        <span style={{ fontSize: '0.72rem', fontWeight: '600', color: '#64748b', marginLeft: '5px' }}>
                          vs {keyMetrics.avg_sleep_90d}h
                        </span>
                      </div>
                    </div>
                  )}

                  <div
                    style={{
                      background: '#f8fafc',
                      border: '1px solid #e2e8f0',
                      borderRadius: '12px',
                      padding: '10px 12px'
                    }}
                  >
                    <div style={{ fontSize: '0.68rem', fontWeight: '800', color: '#64748b', textTransform: 'uppercase' }}>
                      Overload (Last 7d)
                    </div>
                    <div style={{ fontSize: '0.96rem', fontWeight: '800', color: keyMetrics.recent_7d_overload_days >= 2 ? '#e11d48' : '#059669', marginTop: '3px' }}>
                      {keyMetrics.recent_7d_overload_days ?? 0} day{keyMetrics.recent_7d_overload_days === 1 ? '' : 's'}
                    </div>
                  </div>

                  {keyMetrics.top_behavior && (
                    <div
                      style={{
                        background: '#f8fafc',
                        border: '1px solid #e2e8f0',
                        borderRadius: '12px',
                        padding: '10px 12px'
                      }}
                    >
                      <div style={{ fontSize: '0.68rem', fontWeight: '800', color: '#64748b', textTransform: 'uppercase' }}>
                        Top Sensory Cue
                      </div>
                      <div style={{ fontSize: '0.84rem', fontWeight: '800', color: '#5b21b6', marginTop: '3px' }}>
                        {keyMetrics.top_behavior}
                      </div>
                    </div>
                  )}

                  {keyMetrics.top_intervention && (
                    <div
                      style={{
                        background: '#f8fafc',
                        border: '1px solid #e2e8f0',
                        borderRadius: '12px',
                        padding: '10px 12px'
                      }}
                    >
                      <div style={{ fontSize: '0.68rem', fontWeight: '800', color: '#64748b', textTransform: 'uppercase' }}>
                        Top Support Used
                      </div>
                      <div style={{ fontSize: '0.84rem', fontWeight: '800', color: '#0f766e', marginTop: '3px' }}>
                        {keyMetrics.top_intervention}
                      </div>
                    </div>
                  )}
                </div>
              )}

              {/* Key Data-Backed Findings from 90-Day Logs */}
              {keyFindings.length > 0 && (
                <div style={{ marginTop: '14px', paddingTop: '12px', borderTop: '1px solid #f3e8ff' }}>
                  <div style={{ display: 'flex', alignItems: 'center', gap: '6px', marginBottom: '7px' }}>
                    <CheckCircle2 size={14} style={{ color: '#6d28d9' }} />
                    <span
                      style={{
                        fontFamily: 'var(--font-heading)',
                        fontSize: '0.74rem',
                        fontWeight: '800',
                        color: '#4338ca',
                        textTransform: 'uppercase',
                        letterSpacing: '0.04em'
                      }}
                    >
                      Key Patterns Found in Logs
                    </span>
                  </div>
                  <ul style={{ margin: 0, paddingLeft: '18px', fontSize: '0.8rem', color: '#334155', lineHeight: '1.5', display: 'flex', flexDirection: 'column', gap: '4px' }}>
                    {keyFindings.map((finding, i) => (
                      <li key={i}>{finding}</li>
                    ))}
                  </ul>
                </div>
              )}

              {/* Footnote Context */}
              <div
                style={{
                  display: 'flex',
                  alignItems: 'flex-start',
                  gap: '8px',
                  marginTop: '14px',
                  fontSize: '0.76rem',
                  color: '#64748b',
                  lineHeight: '1.45'
                }}
              >
                <Info size={15} style={{ color: '#7c3aed', flexShrink: 0, marginTop: '2px' }} />
                <span>
                  {isFallback ? 'Computed by local heuristic analyzer' : `Synthesized by ${data.model_used || 'Gemini AI'}`} using {daysAnalyzed} logged days
                  {dateRange?.from && dateRange?.to ? ` (${dateRange.from} to ${dateRange.to})` : ''} interpreted through your saved clinical profile and active challenges.
                </span>
              </div>
            </div>
          )}

          {/* Collapsed State Bar (when user toggles analysis off) */}
          {!showAnalysis && (
            <div
              style={{
                background: '#ffffff',
                borderRadius: '18px',
                padding: '14px 20px',
                marginBottom: '18px',
                border: '1.5px solid #ddd6fe',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                boxShadow: '0 2px 6px rgba(0, 0, 0, 0.03)',
                gap: '10px'
              }}
            >
              <span
                style={{
                  fontSize: '0.86rem',
                  color: '#64748b',
                  display: 'flex',
                  alignItems: 'center',
                  gap: '8px'
                }}
              >
                <Info size={16} style={{ color: '#7c3aed', flexShrink: 0 }} />
                Nervous system analysis narrative is currently hidden.
              </span>
              <button
                type="button"
                onClick={toggleAnalysisOption}
                style={{
                  background: 'none',
                  border: 'none',
                  color: '#7c3aed',
                  fontWeight: '700',
                  fontSize: '0.85rem',
                  cursor: 'pointer',
                  display: 'inline-flex',
                  alignItems: 'center',
                  gap: '5px',
                  padding: '4px 8px'
                }}
              >
                <Eye size={15} />
                <span>Show Narrative</span>
              </button>
            </div>
          )}

          {/* 3-DAY MOOD FORECAST SECTION */}
          <div>
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'space-between',
                marginBottom: '14px',
                padding: '0 4px',
                gap: '10px'
              }}
            >
              <div style={{ display: 'flex', alignItems: 'center', gap: '8px' }}>
                <Calendar size={18} style={{ color: '#6d28d9', flexShrink: 0 }} />
                <h3
                  style={{
                    fontFamily: 'var(--font-heading)',
                    fontSize: '0.94rem',
                    fontWeight: '800',
                    color: '#1e1b4b',
                    letterSpacing: '0.04em',
                    textTransform: 'uppercase',
                    margin: 0,
                    lineHeight: '1.2'
                  }}
                >
                  Upcoming 3-Day Mood & Trigger Risks
                </h3>
              </div>
              <span
                style={{
                  fontSize: '0.74rem',
                  fontWeight: '700',
                  color: '#6d28d9',
                  background: '#ffffff',
                  padding: '4px 12px',
                  borderRadius: '999px',
                  border: '1.5px solid #ddd6fe',
                  boxShadow: '0 2px 4px rgba(0,0,0,0.03)',
                  lineHeight: '1',
                  flexShrink: 0
                }}
              >
                Next 72 Hours
              </span>
            </div>

            {/* Grid of 3 Separate Cards (Responsive 3-Column on Desktop/Tablet, 1-Column on Phone) */}
            <div className="forecast-cards-grid">
              {(data.mood_forecast || []).map((item, idx) => {
                const moodStyle = getMoodVisuals(item.predicted_mood);
                const riskStyle = getRiskVisuals(item.primary_trigger_risk, item.risk_level);
                const RiskIcon = riskStyle.icon;
                const formattedDay = formatForecastDay(item.date || item.day, idx);

                return (
                  <div
                    key={idx}
                    className="forecast-single-card"
                    style={{
                      background: '#ffffff',
                      borderRadius: '20px',
                      padding: '18px 16px',
                      border: `1.5px solid ${moodStyle.cardBorder}`,
                      boxShadow: '0 4px 14px rgba(15, 23, 42, 0.05)',
                      display: 'flex',
                      flexDirection: 'column',
                      justifyContent: 'space-between',
                      gap: '14px',
                      position: 'relative',
                      overflow: 'hidden'
                    }}
                  >
                    {/* Top colored accent line */}
                    <div
                      style={{
                        position: 'absolute',
                        top: 0,
                        left: 0,
                        right: 0,
                        height: '4px',
                        background: moodStyle.badgeColor
                      }}
                    />

                    <div>
                      {/* Day Label & Badge Header */}
                      <div style={{ marginBottom: '12px', display: 'flex', flexDirection: 'column', gap: '6px' }}>
                        <div
                          style={{
                            display: 'flex',
                            alignItems: 'baseline',
                            justifyContent: 'space-between',
                            gap: '6px'
                          }}
                        >
                          <span
                            style={{
                              fontFamily: 'var(--font-heading)',
                              fontSize: '0.94rem',
                              fontWeight: '800',
                              color: '#1e293b',
                              lineHeight: '1.25'
                            }}
                          >
                            {formattedDay.title}
                          </span>
                          {formattedDay.subDate && (
                            <span
                              style={{
                                fontSize: '0.74rem',
                                color: '#64748b',
                                fontWeight: '700',
                                lineHeight: '1.2'
                              }}
                            >
                              {formattedDay.subDate}
                            </span>
                          )}
                        </div>

                        <div>
                          <span
                            style={{
                              fontSize: '0.7rem',
                              fontWeight: '700',
                              padding: '3px 10px',
                              borderRadius: '999px',
                              background: moodStyle.badgeBg,
                              color: moodStyle.badgeColor,
                              border: `1px solid ${moodStyle.badgeBorder}`,
                              display: 'inline-flex',
                              alignItems: 'center',
                              gap: '4px',
                              lineHeight: '1.2'
                            }}
                          >
                            {moodStyle.label}
                          </span>
                        </div>
                      </div>

                      {/* Predicted Mood Section */}
                      <div
                        style={{
                          background: '#f8fafc',
                          borderRadius: '14px',
                          padding: '12px 14px',
                          border: '1px solid #f1f5f9',
                          display: 'flex',
                          flexDirection: 'column',
                          gap: '6px'
                        }}
                      >
                        <span
                          style={{
                            fontSize: '0.68rem',
                            color: '#94a3b8',
                            fontWeight: '800',
                            letterSpacing: '0.05em',
                            textTransform: 'uppercase',
                            display: 'block',
                            lineHeight: '1'
                          }}
                        >
                          Predicted Disposition
                        </span>
                        <div
                          style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: '10px'
                          }}
                        >
                          <span
                            style={{
                              fontSize: '1.85rem',
                              lineHeight: '1',
                              display: 'inline-flex',
                              alignItems: 'center',
                              justifyContent: 'center',
                              filter: 'drop-shadow(0 1px 2px rgba(0,0,0,0.1))'
                            }}
                            role="img"
                            aria-label={item.predicted_mood}
                          >
                            {moodStyle.emoji}
                          </span>
                          <span
                            style={{
                              fontFamily: 'var(--font-heading)',
                              fontSize: '1.14rem',
                              fontWeight: '800',
                              color: '#0f172a',
                              lineHeight: '1.2'
                            }}
                          >
                            {item.predicted_mood || 'Calm'}
                          </span>
                        </div>
                      </div>
                    </div>

                    {/* Primary Trigger Risk Card Footer */}
                    <div
                      style={{
                        background: riskStyle.bg,
                        border: `1.5px solid ${riskStyle.border}`,
                        borderRadius: '14px',
                        padding: '12px 14px',
                        marginTop: 'auto',
                        display: 'flex',
                        flexDirection: 'column',
                        gap: '6px'
                      }}
                    >
                      <div
                        style={{
                          display: 'flex',
                          alignItems: 'center',
                          justifyContent: 'space-between',
                          gap: '6px',
                          flexWrap: 'wrap'
                        }}
                      >
                        <div
                          style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: '5px',
                            fontSize: '0.72rem',
                            fontWeight: '800',
                            color: riskStyle.color,
                            letterSpacing: '0.04em',
                            textTransform: 'uppercase',
                            lineHeight: '1.2'
                          }}
                        >
                          <RiskIcon size={14} style={{ flexShrink: 0 }} />
                          <span>Trigger Risk</span>
                        </div>
                        <span
                          style={{
                            fontSize: '0.66rem',
                            fontWeight: '800',
                            color: riskStyle.color,
                            textTransform: 'uppercase',
                            letterSpacing: '0.04em',
                            padding: '2px 7px',
                            borderRadius: '6px',
                            background: 'rgba(255, 255, 255, 0.75)',
                            border: `1px solid ${riskStyle.border}`,
                            lineHeight: '1.2'
                          }}
                        >
                          {riskStyle.tag}
                        </span>
                      </div>
                      <p
                        style={{
                          margin: 0,
                          fontSize: '0.82rem',
                          color: '#334155',
                          lineHeight: '1.45',
                          fontWeight: '500'
                        }}
                      >
                        {item.primary_trigger_risk || 'Low / None observed.'}
                      </p>
                      {Array.isArray(item.recommended_interventions) && item.recommended_interventions.length > 0 && (
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '4px', marginTop: '4px' }}>
                          {item.recommended_interventions.map((tip, tipIdx) => (
                            <span
                              key={tipIdx}
                              style={{
                                fontSize: '0.68rem',
                                fontWeight: '700',
                                padding: '2px 8px',
                                borderRadius: '999px',
                                background: 'rgba(255, 255, 255, 0.85)',
                                color: '#0f766e',
                                border: '1px solid #99f6e4'
                              }}
                            >
                              {tip}
                            </span>
                          ))}
                        </div>
                      )}
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        </div>
      )}
    </section>
  );
}
